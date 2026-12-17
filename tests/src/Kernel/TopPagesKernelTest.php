<?php

namespace Drupal\Tests\oit\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\oit\Plugin\TopPages;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel test for TopPages against real aliases, node access and blocks.
 *
 * Proves titles come from the database (no HTTP request to the site), that
 * unpublished nodes are skipped for anonymous users, and that the block is
 * saved from the Drupal state written by the GitHub workflow.
 */
#[Group('oit')]
#[RunTestsInSeparateProcesses]
#[CoversClass(TopPages::class)]
class TopPagesKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'node',
    'text',
    'options',
    'key',
    'encrypt',
    'path_alias',
    'block',
    'block_content',
    'oit',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('block_content');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['user', 'filter', 'node', 'block_content']);

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    FieldStorageConfig::create([
      'field_name' => 'body',
      'entity_type' => 'block_content',
      'type' => 'text_with_summary',
    ])->save();
    FieldConfig::create([
      'field_name' => 'body',
      'entity_type' => 'block_content',
      'bundle' => 'basic',
      'label' => 'Body',
    ])->save();

    // Anonymous users may view published content, as on the site.
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['access content']);
  }

  /**
   * Creates a node with an alias.
   */
  protected function createAliasedNode(string $alias, string $title, bool $published = TRUE): void {
    $node = Node::create([
      'type' => 'page',
      'title' => $title,
      'status' => $published,
    ]);
    $node->save();
    PathAlias::create([
      'path' => '/node/' . $node->id(),
      'alias' => $alias,
      'langcode' => 'en',
    ])->save();
  }

  /**
   * Tests resolvePages() with real aliases and node access.
   */
  public function testResolvePages(): void {
    $this->createAliasedNode('/services/public', 'Public service');
    $this->createAliasedNode('/services/draft', 'Draft service', FALSE);
    $this->createAliasedNode('/services/labs', 'Computing Labs');

    $pages = $this->container->get('oit.toppages')->resolvePages(
      ['/services/draft', '/services/unknown', '/services/labs', '/services/public'],
      '/services/',
      TopPages::SERVICE_EXCLUDES,
      9,
    );

    $this->assertSame([['title' => 'Public service', 'url' => '/services/public']], $pages);
  }

  /**
   * Tests getTopPages() saves block 152 from state.
   */
  public function testGetTopPagesSavesBlock(): void {
    $block = BlockContent::create([
      'id' => 152,
      'type' => 'basic',
      'info' => 'Top Service Pages',
      'body' => ['value' => 'old', 'format' => 'plain_text'],
    ]);
    $block->save();

    $paths = ['/services/draft', '/tutorial/ignored'];
    $this->createAliasedNode('/services/draft', 'Draft service', FALSE);
    for ($i = 1; $i <= 10; $i++) {
      $this->createAliasedNode("/services/s$i", "Service <$i>");
      $paths[] = "/services/s$i";
    }

    $yesterday = (new \DateTimeImmutable('now', new \DateTimeZone('America/Denver')))
      ->modify('-1 day')
      ->format('Ymd');
    $this->container->get('state')->set(TopPages::STATE_KEY, base64_encode(json_encode([
      'date' => $yesterday,
      'paths' => $paths,
    ], JSON_UNESCAPED_SLASHES)));

    $this->container->get('oit.toppages')->getTopPages();

    $body = BlockContent::load(152)->get('body')->value;
    $this->assertStringContainsString("<h2><a href='/services#az'>Top Service Pages</a></h2>", $body);
    $this->assertSame(9, substr_count($body, '<li class="truncate">'));
    $this->assertStringContainsString('<a href="/services/s1">Service &lt;1&gt;</a>', $body);
    $this->assertStringContainsString('<a href="/services/s9">', $body);
    $this->assertStringNotContainsString('/services/s10', $body);
    $this->assertStringNotContainsString('Draft service', $body);
  }

  /**
   * Tests the block is left alone when the state is missing.
   */
  public function testMissingStateLeavesBlock(): void {
    BlockContent::create([
      'id' => 153,
      'type' => 'basic',
      'info' => 'Top Tutorials',
      'body' => ['value' => 'old', 'format' => 'plain_text'],
    ])->save();

    $this->container->get('oit.toppages')->getTopTutorials();

    $this->assertSame('old', BlockContent::load(153)->get('body')->value);
  }

}
