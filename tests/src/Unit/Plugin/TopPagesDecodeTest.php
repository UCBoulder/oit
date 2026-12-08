<?php

namespace Drupal\Tests\oit\Unit\Plugin;

use Drupal\oit\Plugin\TopPages;
use Drupal\Tests\UnitTestCase as DrupalUnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for TopPages::decodeState().
 */
#[Group('oit')]
#[CoversClass(TopPages::class)]
class TopPagesDecodeTest extends DrupalUnitTestCase {

  /**
   * Tests decodeState().
   *
   * @param string|null $value
   *   The raw state value.
   * @param array $expected
   *   The expected result.
   */
  #[DataProvider('decodeProvider')]
  public function testDecodeState(?string $value, array $expected): void {
    $now = new \DateTimeImmutable('2026-12-08 10:00:00', new \DateTimeZone('America/Denver'));
    $this->assertSame($expected, TopPages::decodeState($value, $now));
  }

  /**
   * Encode data the way the workflow does.
   *
   * @param mixed $data
   *   The data to encode.
   *
   * @return string
   *   Base64-encoded JSON.
   */
  protected static function encode(mixed $data): string {
    return base64_encode(json_encode($data, JSON_UNESCAPED_SLASHES));
  }

  /**
   * Data provider.
   *
   * @return array<string, array>
   *   Test cases.
   */
  public static function decodeProvider(): array {
    $paths = ['/services/a', '/tutorial/b'];
    $invalid = ['status' => 'invalid', 'date' => NULL, 'paths' => []];
    return [
      'yesterday is ok' => [
        self::encode(['date' => '20261207', 'paths' => $paths]),
        ['status' => 'ok', 'date' => '20261207', 'paths' => $paths],
      ],
      'today' => [
        self::encode(['date' => '20261208', 'paths' => $paths]),
        ['status' => 'today', 'date' => '20261208', 'paths' => $paths],
      ],
      'stale' => [
        self::encode(['date' => '20261201', 'paths' => $paths]),
        ['status' => 'stale', 'date' => '20261201', 'paths' => $paths],
      ],
      'future' => [
        self::encode(['date' => '20261209', 'paths' => $paths]),
        $invalid,
      ],
      'null is missing' => [
        NULL,
        ['status' => 'missing', 'date' => NULL, 'paths' => []],
      ],
      'empty string is missing' => [
        '',
        ['status' => 'missing', 'date' => NULL, 'paths' => []],
      ],
      'bad base64' => ['!!!not base64', $invalid],
      'not json' => [base64_encode('not json'), $invalid],
      'paths not a list' => [
        self::encode(['date' => '20261207', 'paths' => ['a' => '/services/a']]),
        $invalid,
      ],
      'paths with non-string' => [
        self::encode(['date' => '20261207', 'paths' => ['/services/a', 5]]),
        $invalid,
      ],
      'bad date format' => [
        self::encode(['date' => '2026-12-07', 'paths' => $paths]),
        $invalid,
      ],
      'impossible date' => [
        self::encode(['date' => '20261332', 'paths' => $paths]),
        $invalid,
      ],
      'foreign paths filtered' => [
        self::encode([
          'date' => '20261207',
          'paths' => ['/services/x', '/tutorial/y', '/admin/z', 'http://evil/services/'],
        ]),
        ['status' => 'ok', 'date' => '20261207', 'paths' => ['/services/x', '/tutorial/y']],
      ],
    ];
  }

}
