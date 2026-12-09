<?php

namespace Drupal\oit\Plugin;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\State\StateInterface;
use Drupal\path_alias\AliasManagerInterface;

/**
 * Plugin to build the top pages blocks from paths stored in Drupal state.
 *
 * The paths are written by the top pages GitHub workflow. Each path is
 * resolved to a node through its path alias, and the node title is used as
 * the link text. Only nodes that anonymous users can view are listed.
 *
 * @TopPages (
 *   id = "top_pages",
 *   title = @Translation("Top Pages"),
 *   description = @Translation("Get top pages from Drupal state.")
 * )
 */
class TopPages {

  /**
   * State key holding the base64-encoded JSON written by the GitHub workflow.
   */
  const STATE_KEY = 'oit.top_pages';

  /**
   * Number of links in each block.
   */
  const BLOCK_COUNT = 9;

  /**
   * Title fragments excluded from Top Service Pages.
   */
  const SERVICE_EXCLUDES = [
    'Federated Identity Service',
    'Computing Labs',
  ];

  /**
   * Title fragments excluded from Top Tutorials.
   */
  const TUTORIAL_EXCLUDES = [
    'Federated Identity Service',
    'Clear the Mobile Web Browser Cache',
    'Clear the Web Browser Cache',
  ];

  /**
   * The oit logging channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * Send teams alert.
   *
   * @var \Drupal\oit\Plugin\TeamsAlert
   */
  protected $teamsAlert;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The state service.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * The path alias manager.
   *
   * @var \Drupal\path_alias\AliasManagerInterface
   */
  protected $aliasManager;

  /**
   * Constructs a new TopPages object.
   *
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $channelFactory
   *   The logger channel factory.
   * @param \Drupal\oit\Plugin\TeamsAlert $teams_alert
   *   The Teams alert service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   * @param \Drupal\path_alias\AliasManagerInterface $alias_manager
   *   The path alias manager.
   */
  public function __construct(
    LoggerChannelFactoryInterface $channelFactory,
    TeamsAlert $teams_alert,
    EntityTypeManagerInterface $entity_type_manager,
    StateInterface $state,
    AliasManagerInterface $alias_manager,
  ) {
    $this->logger = $channelFactory->get('oit');
    $this->teamsAlert = $teams_alert;
    $this->entityTypeManager = $entity_type_manager;
    $this->state = $state;
    $this->aliasManager = $alias_manager;
  }

  /**
   * Decode and validate the top pages state value.
   *
   * @param string|null $value
   *   The raw state value: base64-encoded JSON, or NULL when unset.
   * @param \DateTimeImmutable $now
   *   The current time, in the timezone used to compute dates.
   *
   * @return array{status: 'ok'|'today'|'stale'|'missing'|'invalid', date: ?string, paths: list<string>}
   *   The status, the data date (YYYYMMDD) and the filtered paths.
   */
  public static function decodeState(?string $value, \DateTimeImmutable $now): array {
    $invalid = ['status' => 'invalid', 'date' => NULL, 'paths' => []];

    if ($value === NULL || $value === '') {
      return ['status' => 'missing', 'date' => NULL, 'paths' => []];
    }

    $json = base64_decode($value, TRUE);
    if ($json === FALSE) {
      return $invalid;
    }
    $data = json_decode($json, TRUE);
    if (!is_array($data)) {
      return $invalid;
    }

    $date = $data['date'] ?? NULL;
    if (!is_string($date) || !preg_match('/^\d{8}$/', $date)) {
      return $invalid;
    }
    $parsed = \DateTimeImmutable::createFromFormat('!Ymd', $date, $now->getTimezone());
    if ($parsed === FALSE || $parsed->format('Ymd') !== $date) {
      return $invalid;
    }

    $paths = $data['paths'] ?? NULL;
    if (!is_array($paths) || !array_is_list($paths)) {
      return $invalid;
    }
    foreach ($paths as $path) {
      if (!is_string($path)) {
        return $invalid;
      }
    }
    $paths = array_values(array_filter($paths, static fn (string $path): bool => str_starts_with($path, '/services/') || str_starts_with($path, '/tutorial/')));

    $today = $now->format('Ymd');
    $yesterday = $now->modify('-1 day')->format('Ymd');
    if ($date > $today) {
      return $invalid;
    }
    if ($date === $today) {
      $status = 'today';
    }
    elseif ($date === $yesterday) {
      $status = 'ok';
    }
    else {
      $status = 'stale';
    }

    return ['status' => $status, 'date' => $date, 'paths' => $paths];
  }

  /**
   * Load top pages paths from Drupal state.
   *
   * Logs and alerts when the data is not usable.
   *
   * @param string $block_title
   *   The block title, used in log and alert messages.
   *
   * @return list<string>
   *   The paths, or an empty list when the data is not usable.
   */
  private function fetchData(string $block_title): array {
    $value = $this->state->get(self::STATE_KEY);
    if ($value !== NULL && !is_string($value)) {
      // A non-string value cannot be valid; force the invalid status.
      $value = '!';
    }

    // Hard-coded to Denver: the workflow runs in the Mountain-time evening,
    // when the runner's UTC "yesterday" matches Denver's date.
    $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Denver'));
    $result = self::decodeState($value, $now);
    $status = $result['status'];

    if ($status === 'ok') {
      return $result['paths'];
    }
    if ($status === 'today') {
      $this->logger->warning('Top pages data for @title is dated today, not yesterday.', ['@title' => $block_title]);
      return $result['paths'];
    }

    $this->logger->error('Top pages data for @title is @status.', [
      '@title' => $block_title,
      '@status' => $status,
    ]);
    $this->teamsAlert->sendMessage("$block_title: top pages data is $status" . ($result['date'] ? " (date {$result['date']})" : ''), ['live']);
    return [];
  }

  /**
   * Resolve paths to anonymously viewable nodes and their titles.
   *
   * Paths are kept in order. A path is skipped when it does not start with
   * $prefix, has no alias pointing to a node, points to a node anonymous
   * users cannot view, or the node title contains one of $excludes or
   * repeats a title already listed.
   *
   * @param list<string> $paths
   *   Aliased paths, most visited first.
   * @param string $prefix
   *   Only paths starting with this prefix are used.
   * @param list<string> $excludes
   *   Case-sensitive title fragments to skip.
   * @param int $limit
   *   The maximum number of pages to return.
   *
   * @return list<array{title: string, url: string}>
   *   The resolved pages.
   */
  public function resolvePages(array $paths, string $prefix, array $excludes, int $limit): array {
    $nids = [];
    foreach ($paths as $path) {
      if (!str_starts_with($path, $prefix) || isset($nids[$path])) {
        continue;
      }
      $system_path = $this->aliasManager->getPathByAlias($path);
      if (preg_match('#^/node/(\d+)$#', $system_path, $matches)) {
        $nids[$path] = (int) $matches[1];
      }
    }
    if (!$nids) {
      return [];
    }

    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple(array_unique(array_values($nids)));
    $anonymous = new AnonymousUserSession();

    $pages = [];
    $titles = [];
    foreach ($nids as $path => $nid) {
      $node = $nodes[$nid] ?? NULL;
      // Covers unpublished nodes and permissions_by_term restrictions, which
      // send anonymous visitors to the SSO login.
      if ($node === NULL || !$node->access('view', $anonymous)) {
        continue;
      }
      $title = trim((string) $node->label());
      if ($title === '' || isset($titles[$title])) {
        continue;
      }
      foreach ($excludes as $exclude) {
        if (str_contains($title, $exclude)) {
          continue 2;
        }
      }
      $titles[$title] = TRUE;
      $pages[] = ['title' => $title, 'url' => $path];
      if (count($pages) >= $limit) {
        break;
      }
    }

    return $pages;
  }

  /**
   * Top Pages List.
   */
  public function getTopPages(): void {
    $paths = $this->fetchData('Top Service Pages');
    if (!$paths) {
      return;
    }
    $top_pages = $this->resolvePages($paths, '/services/', self::SERVICE_EXCLUDES, self::BLOCK_COUNT);
    $this->buildSaveBlock(self::BLOCK_COUNT, $top_pages, 152, "Top Service Pages", "/services#az", "top-services");
  }

  /**
   * Top Tutorials List.
   */
  public function getTopTutorials(): void {
    $paths = $this->fetchData('Top Tutorials');
    if (!$paths) {
      return;
    }
    $top_tutorials = $this->resolvePages($paths, '/tutorial/', self::TUTORIAL_EXCLUDES, self::BLOCK_COUNT);
    $this->buildSaveBlock(self::BLOCK_COUNT, $top_tutorials, 153, "Top Tutorials", "/tutorial/search", "top-tutorials");
  }

  /**
   * Build an HTML list and save it to a block content entity.
   *
   * @param int $count
   *   The expected number of items in the list.
   * @param array<int, array{title: string, url: string}> $top_pages
   *   Array of page data with 'title' and 'url' keys.
   * @param int $block_id
   *   The block content entity ID to update.
   * @param string $block_title
   *   The heading text for the block.
   * @param string $block_url
   *   The URL the block heading should link to.
   * @param string $block_class
   *   CSS class to apply to the list element.
   */
  private function buildSaveBlock($count, array $top_pages, $block_id, $block_title, $block_url, $block_class): void {
    if (count($top_pages) == $count) {
      $top_list_html = "<h2><a href='$block_url'>$block_title</a></h2><ul class='$block_class gray-links force-list-style'>\n";

      foreach ($top_pages as $page) {
        $top_list_html .= '<li class="truncate"><a href="' . Html::escape($page['url']) . '">' . Html::escape($page['title']) . "</a></li>\n";
      }

      $top_list_html .= '</ul>';

      $block = $this->entityTypeManager->getStorage('block_content');
      $tsp_block = $block->load($block_id);
      if ($tsp_block === NULL) {
        $this->logger->error('@title block @id does not exist.', [
          '@title' => $block_title,
          '@id' => $block_id,
        ]);
        return;
      }
      $tsp_block->body->value = $top_list_html;
      $tsp_block->body->format = 'rich_text';
      $tsp_block->save();

      $this->logger->debug("Fetched $block_title and updated block.");
    }
    else {
      $this->teamsAlert->sendMessage($block_title . ' count set to ' . $count . ', but the returned count is ' . count($top_pages) . ' instead. So no update happened.', ['live']);
      $this->logger->debug($block_title . ' count set to ' . $count . ', but the returned count is ' . count($top_pages) . ' instead. So no update happened.');
    }
  }

}
