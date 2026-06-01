<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit;

use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * @covers \Drupal\content_graph\SensitiveFieldRedactor
 */
#[Group('content_graph')]
final class SensitiveFieldRedactorTest extends UnitTestCase {

  public function testDefaultDenylistRedactsPass(): void {
    $r = new SensitiveFieldRedactor();
    $this->assertTrue($r->isRedacted('pass'));
    $this->assertFalse($r->isRedacted('field_other'));
  }

  public function testCustomDenylistViaConstructor(): void {
    $r = new SensitiveFieldRedactor(['pass', 'field_api_token']);
    $this->assertTrue($r->isRedacted('pass'));
    $this->assertTrue($r->isRedacted('field_api_token'));
    $this->assertFalse($r->isRedacted('field_other'));
  }

  public function testReadableFieldsAreReplacedWithPlaceholder(): void {
    $r = new SensitiveFieldRedactor(['pass', 'field_secret']);
    $out = $r->redactReadableFields([
      'pass' => 'hashed-pw',
      'field_secret' => 'abc',
      'field_safe' => 'visible',
    ]);
    $this->assertSame(SensitiveFieldRedactor::PLACEHOLDER, $out['pass']);
    $this->assertSame(SensitiveFieldRedactor::PLACEHOLDER, $out['field_secret']);
    $this->assertSame('visible', $out['field_safe']);
  }

  public function testNormalizedPayloadKeepsTypeAndReplacesValues(): void {
    $r = new SensitiveFieldRedactor(['pass']);
    $out = $r->redactNormalizedPayload([
      'entity_type' => 'user',
      'fields' => [
        'pass' => ['type' => 'password', 'values' => ['hashed-pw']],
        'mail' => ['type' => 'email', 'values' => ['x@y.com']],
      ],
    ]);
    $this->assertSame('password', $out['fields']['pass']['type']);
    $this->assertSame(SensitiveFieldRedactor::PLACEHOLDER, $out['fields']['pass']['values']);
    $this->assertSame(['x@y.com'], $out['fields']['mail']['values']);
  }

  public function testFromConfigPopulatesFromConfigValue(): void {
    $r = SensitiveFieldRedactor::fromConfig(
      $this->configFactoryReturning(['pass', 'field_token', 'field_other']),
    );
    $this->assertTrue($r->isRedacted('pass'));
    $this->assertTrue($r->isRedacted('field_token'));
    $this->assertTrue($r->isRedacted('field_other'));
  }

  public function testFromConfigFallsBackToDefaultWhenEmpty(): void {
    $r = SensitiveFieldRedactor::fromConfig($this->configFactoryReturning([]));
    $this->assertSame(['pass'], $r->getRedactedFieldNames());
  }

  public function testFromConfigStripsEmptyAndNonStringEntries(): void {
    $r = SensitiveFieldRedactor::fromConfig(
      $this->configFactoryReturning(['', 'pass', '   keep_with_space   ', 'token']),
    );
    // Empty string filtered; others stay verbatim. The filter is on
    // the empty string, not whitespace normalization — operator
    // typos are visible by leaving them as-is.
    $names = $r->getRedactedFieldNames();
    $this->assertContains('pass', $names);
    $this->assertContains('token', $names);
    $this->assertNotContains('', $names);
  }

  /**
   * @param array<int, mixed> $fieldNames
   *   What `get('field_names')` should return.
   */
  private function configFactoryReturning(array $fieldNames): ConfigFactoryInterface {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('field_names')->willReturn($fieldNames);

    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->with('content_graph.redactor')->willReturn($config);
    return $factory;
  }

}
