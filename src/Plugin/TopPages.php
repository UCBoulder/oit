<?php

namespace Drupal\oit\Plugin;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactory;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\State\StateInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use GuzzleHttp\ClientInterface;

/**
 * Plugin to build the top pages blocks from paths stored in Drupal state.
 *
 * The paths are written by the top pages GitHub workflow.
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
   * Host to pull page from.
   *
   * @var string
   */
  private $host;

  /**
   * Iteration.
   *
   * @var int
   */
  private $iteration;

  /**
   * Top pages json.
   *
   * @var array<int, array<string, mixed>>
   */
  private $fullTopPages;

  /**
   * The Teams logging channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * ConfigFactory.
   *
   * @var \Drupal\Core\Config\ConfigFactory
   */
  protected $configFactory;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected $requestStack;

  /**
   * Send teams alert.
   *
   * @var \Drupal\oit\Plugin\TeamsAlert
   */
  protected $teamsAlert;

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected $httpClient;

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
   * Constructs a new TopPages object.
   *
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $channelFactory
   *   The logger channel factory.
   * @param \Drupal\Core\Config\ConfigFactory $config_factory
   *   The config factory.
   * @param \Symfony\Component\HttpFoundation\RequestStack $request_stack
   *   The request stack.
   * @param \GuzzleHttp\ClientInterface $http_client
   *   The HTTP client.
   * @param \Drupal\oit\Plugin\TeamsAlert $teams_alert
   *   The Teams alert service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(
    LoggerChannelFactoryInterface $channelFactory,
    ConfigFactory $config_factory,
    RequestStack $request_stack,
    ClientInterface $http_client,
    TeamsAlert $teams_alert,
    EntityTypeManagerInterface $entity_type_manager,
    StateInterface $state,
  ) {
    $this->logger = $channelFactory->get('oit');
    $this->configFactory = $config_factory;
    $this->requestStack = $request_stack;
    $this->httpClient = $http_client;
    $this->teamsAlert = $teams_alert;
    $this->entityTypeManager = $entity_type_manager;
    $this->state = $state;

    $this->host = $this->requestStack->getCurrentRequest()->getSchemeAndHttpHost();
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
   * @param string $block_title
   *   The block title, used in log and alert messages.
   */
  private function fetchData(string $block_title): void {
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
      $this->fullTopPages = $result['paths'];
    }
    elseif ($status === 'today') {
      $this->fullTopPages = $result['paths'];
      $this->logger->warning('Top pages data for @title is dated today, not yesterday.', ['@title' => $block_title]);
    }
    else {
      $this->fullTopPages = [];
      $this->logger->error('Top pages data for @title is @status.', [
        '@title' => $block_title,
        '@status' => $status,
      ]);
      $this->teamsAlert->sendMessage("$block_title: top pages data is $status" . ($result['date'] ? " (date {$result['date']})" : ''), ['live']);
    }

    $this->whitelistIp();
  }

  /**
   * Whitelist ip to prevent ban.
   */
  public function whitelistIp(): void {
    // Get current user ip.
    $ip = $this->requestStack->getCurrentRequest()->getClientIp();
    if (empty($ip)) {
      return;
    }
    $autoban_settings = $this->configFactory->getEditable('autoban.settings');
    $whitelist_raw = $autoban_settings->get('autoban_whitelist') ?? '';
    $entries = array_filter(array_map('trim', explode("\n", $whitelist_raw)));
    // Add ip to whitelist if it doesn't already exist (exact match).
    if (!in_array($ip, $entries, TRUE)) {
      $entries[] = $ip;
      $autoban_settings->set('autoban_whitelist', implode("\n", $entries))->save();
      $this->logger->debug('Added ip to whitelist: ' . $ip);
    }
  }

  /**
   * Top Pages List.
   */
  public function getTopPages(): void {
    $this->fetchData('Top Service Pages');

    $this->iteration = 0;
    foreach ($this->fullTopPages as $page) {
      $url = $page;

      if (str_starts_with($url, '/services/')) {
        if ($this->iteration < 9) {
          $title = $this->titleLookup($url);

          // If title does not contain 'Log in'.
          if (str_contains($title, 'Log in') ||
            str_contains($title, 'Federated Identity Service') ||
            str_contains($title, 'Computing Labs')
          ) {
            continue;
          }

          // If Title already exists.
          if (isset($top_pages)) {
            $titles = array_column($top_pages, 'title');
            if (in_array($title, $titles)) {
              continue;
            }
          }

          $top_pages[] = [
            'title' => $title,
            'url' => $url,
          ];

          $this->iteration++;
        }
      }
    }

    if (isset($top_pages)) {
      $this->buildSaveBlock(9, $top_pages, 152, "Top Service Pages", "/services#az", "top-services");
    }

  }

  /**
   * Top Tutorials List.
   */
  public function getTopTutorials(): void {
    $this->fetchData('Top Tutorials');

    $this->iteration = 0;

    foreach ($this->fullTopPages as $page) {
      $url = $page;

      if (str_starts_with($url, '/tutorial/')) {
        if ($this->iteration < 9) {
          $title = $this->titleLookup($url);

          // If title does not contain 'Log in'.
          if (str_contains($title, 'Log in') ||
            str_contains($title, 'Federated Identity Service') ||
            str_contains($title, 'Clear the Mobile Web Browser Cache') ||
            str_contains($title, 'Clear the Web Browser Cache')
          ) {
            continue;
          }

          // If Title already exists.
          if (isset($top_tutorials)) {
            $titles = array_column($top_tutorials, 'title');
            if (in_array($title, $titles)) {
              continue;
            }
          }

          $top_tutorials[] = [
            'title' => $title,
            'url' => $url,
          ];

          $this->iteration++;
        }
      }
    }

    if (isset($top_tutorials)) {
      $this->buildSaveBlock(9, $top_tutorials, 153, "Top Tutorials", "/tutorial/search", "top-tutorials");
    }

  }

  /**
   * Build an HTML list and save it to a block content entity.
   *
   * @param int $count
   *   The expected number of items in the list.
   * @param array<int, array{title: string, url: string}>|null $top_pages
   *   Array of page data with 'title' and 'url' keys, or NULL when the
   *   source JSON was faulty.
   * @param int $block_id
   *   The block content entity ID to update.
   * @param string $block_title
   *   The heading text for the block.
   * @param string $block_url
   *   The URL the block heading should link to.
   * @param string $block_class
   *   CSS class to apply to the list element.
   */
  private function buildSaveBlock($count, $top_pages, $block_id, $block_title, $block_url, $block_class): void {
    if ($top_pages === NULL) {
      $this->logger->debug('Faulty JSON');
      $this->teamsAlert->sendMessage("Front Page - $block_title - Faulty JSON", ['live']);
      return;
    }

    // If top_pages is empty, set to empty array.
    if (count($top_pages) == $count) {
      $top_list_html = "<h2><a href='$block_url'>$block_title</a></h2><ul class='$block_class gray-links force-list-style'>\n";

      foreach ($top_pages as $page) {
        $top_list_html .= '<li class="truncate"><a href="' . Html::escape($page['url']) . '">' . Html::escape($page['title']) . "</a></li>\n";
      }

      $top_list_html .= '</ul>';

      $block = $this->entityTypeManager->getStorage('block_content');
      $tsp_block = $block->load($block_id);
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

  /**
   * Fetch a page and parse its HTML title element.
   *
   * @param string $url
   *   The relative URL of the page to fetch.
   *
   * @return string
   *   The page title, or 'Log in' if the page is inaccessible.
   */
  private function titleLookup($url) {
    $response = $this->httpClient->request('GET', $this->host . $url);
    $response_code = $response->getStatusCode();

    if ($response_code == 200) {
      $page = $response->getBody()->getContents();

      if (preg_match("/<title>(.*?)<\/title>/is", $page, $matches)) {
        $title = $matches[1];
      }
      else {
        $title = '';
      }
      $title = explode(' | ', $title)[0];
      // Title is already HTML-encoded; decode so it isn't escaped twice.
      $title = trim(Html::decodeEntities($title));

      // Make sure no redirect to SSO login.
      if ($response->getHeader('Server')[0] != 'nginx') {
        $title = 'Log in';
      }
    }
    else {
      $title = 'Log in';
    }

    return $title;
  }

}
