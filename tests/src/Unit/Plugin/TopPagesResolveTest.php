<?php

namespace Drupal\Tests\oit\Unit\Plugin;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeInterface;
use Drupal\oit\Plugin\TeamsAlert;
use Drupal\oit\Plugin\TopPages;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\Tests\UnitTestCase as DrupalUnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for TopPages::resolvePages().
 */
#[Group('oit')]
#[CoversMethod(TopPages::class, 'resolvePages')]
class TopPagesResolveTest extends DrupalUnitTestCase {

  /**
   * Alias => system path map used by the alias manager mock.
   *
   * @var array<string, string>
   */
  protected array $aliases = [];

  /**
   * Node ID => [title, anonymous access] used by the storage mock.
   *
   * @var array<int, array{0: string, 1: bool}>
   */
  protected array $nodes = [];

  /**
   * Node IDs requested from loadMultiple(), per call.
   *
   * @var list<list<int>>
   */
  protected array $loadCalls = [];

  /**
   * Builds the service with mocked dependencies.
   */
  protected function createTopPages(): TopPages {
    $alias_manager = $this->createMock(AliasManagerInterface::class);
    $alias_manager->method('getPathByAlias')
      ->willReturnCallback(fn (string $alias) => $this->aliases[$alias] ?? $alias);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')
      ->willReturnCallback(function (array $ids) {
        $this->loadCalls[] = array_values($ids);
        $loaded = [];
        foreach ($ids as $id) {
          if (!isset($this->nodes[$id])) {
            continue;
          }
          [$title, $access] = $this->nodes[$id];
          $node = $this->createMock(NodeInterface::class);
          $node->method('label')->willReturn($title);
          $node->method('access')
            ->willReturnCallback(function (string $op, AccountInterface $account) use ($access) {
              $this->assertSame('view', $op);
              $this->assertTrue($account->isAnonymous());
              return $access;
            });
          $loaded[$id] = $node;
        }
        return $loaded;
      });

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('node')->willReturn($storage);

    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));

    return new TopPages(
      $logger_factory,
      $this->createMock(TeamsAlert::class),
      $entity_type_manager,
      $this->createMock(StateInterface::class),
      $alias_manager,
    );
  }

  /**
   * Tests paths resolve to node titles in order, with filtering.
   */
  public function testResolvesInOrderAndFilters(): void {
    $this->aliases = [
      '/services/a' => '/node/1',
      '/services/denied' => '/node/2',
      '/services/b' => '/node/3',
      '/services/same-title' => '/node/4',
      '/services/excluded' => '/node/5',
      '/services/term' => '/taxonomy/term/7',
      '/services/c' => '/node/6',
      '/services/deleted' => '/node/99',
    ];
    $this->nodes = [
      1 => ['Service A', TRUE],
      2 => ['Restricted', FALSE],
      3 => ['  Service B  ', TRUE],
      4 => ['Service A', TRUE],
      5 => ['OIT Computing Labs', TRUE],
      6 => ['Service C', TRUE],
    ];

    $paths = [
      '/services/a',
      '/tutorial/not-a-service',
      '/services/denied',
      '/services/no-alias',
      '/services/b',
      '/services/same-title',
      '/services/excluded',
      '/services/term',
      '/services/deleted',
      '/services/c',
    ];

    $result = $this->createTopPages()->resolvePages($paths, '/services/', ['Computing Labs'], 9);

    $this->assertSame([
      ['title' => 'Service A', 'url' => '/services/a'],
      ['title' => 'Service B', 'url' => '/services/b'],
      ['title' => 'Service C', 'url' => '/services/c'],
    ], $result);
    // All nodes are loaded in one call; the term path is never loaded.
    $this->assertSame([[1, 2, 3, 4, 5, 99, 6]], $this->loadCalls);
  }

  /**
   * Tests the limit stops the list.
   */
  public function testLimit(): void {
    $paths = [];
    for ($i = 1; $i <= 12; $i++) {
      $this->aliases["/tutorial/t$i"] = "/node/$i";
      $this->nodes[$i] = ["Tutorial $i", TRUE];
      $paths[] = "/tutorial/t$i";
    }

    $result = $this->createTopPages()->resolvePages($paths, '/tutorial/', [], 9);

    $this->assertCount(9, $result);
    $this->assertSame('Tutorial 1', $result[0]['title']);
    $this->assertSame('/tutorial/t9', $result[8]['url']);
  }

  /**
   * Tests nothing is loaded when no path resolves to a node.
   */
  public function testNoNodes(): void {
    $result = $this->createTopPages()->resolvePages(['/services/x', '/tutorial/y'], '/services/', [], 9);

    $this->assertSame([], $result);
    $this->assertSame([], $this->loadCalls);
  }

}
