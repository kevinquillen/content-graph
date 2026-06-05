<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_migration\Unit\Commands;

use Drupal\content_graph_canvas_migration\Commands\CanvasMigrationVerifyCommands;
use Drush\Attributes\Argument;
use Drush\Attributes\Command;
use Drush\Attributes\Option;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Smoke test: the command class's structure matches expected
 * command names + arguments + options.
 *
 * Not a behavioral test — those live in the verifier and
 * acknowledgement repository tests. This catches refactoring
 * mistakes (a command removed, an argument renamed, an attribute
 * misspelled) that would break the operator-facing CLI without
 * surfacing in the unit/kernel test suite.
 *
 * @covers \Drupal\content_graph_canvas_migration\Commands\CanvasMigrationVerifyCommands
 */
#[Group('content_graph_canvas_migration')]
final class CanvasMigrationVerifyCommandsStructureTest extends TestCase {

  public function testCommandClassLoadsWithoutErrors(): void {
    $this->assertTrue(class_exists(CanvasMigrationVerifyCommands::class));
  }

  public function testHasAllFourCommandMethods(): void {
    $reflection = new \ReflectionClass(CanvasMigrationVerifyCommands::class);
    foreach (['verify', 'acknowledge', 'revoke', 'listAcknowledgements'] as $method) {
      $this->assertTrue($reflection->hasMethod($method), "Missing method: $method");
    }
  }

  /**
   * Each command method is annotated with the right drush command
   * name. Catches accidental renames.
   *
   * @dataProvider commandNameProvider
   */
  public function testEachCommandMethodHasCorrectDrushCommandAttribute(string $methodName, string $expectedName): void {
    $method = (new \ReflectionClass(CanvasMigrationVerifyCommands::class))->getMethod($methodName);
    $attrs = $method->getAttributes(Command::class);
    $this->assertNotEmpty($attrs, "Method $methodName missing #[CLI\\Command] attribute");
    $command = $attrs[0]->newInstance();
    $this->assertSame($expectedName, $command->name);
  }

  public static function commandNameProvider(): array {
    return [
      'verify' => ['verify', 'canvas-migrate:verify'],
      'acknowledge' => ['acknowledge', 'canvas-migrate:acknowledge'],
      'revoke' => ['revoke', 'canvas-migrate:revoke'],
      'listAcknowledgements' => ['listAcknowledgements', 'canvas-migrate:list-acknowledgements'],
    ];
  }

  public function testVerifyHasFilterAndShowDropsOptions(): void {
    $method = (new \ReflectionClass(CanvasMigrationVerifyCommands::class))->getMethod('verify');
    $optionNames = array_map(
      static fn (\ReflectionAttribute $a): string => $a->newInstance()->name,
      $method->getAttributes(Option::class),
    );
    $this->assertContains('filter', $optionNames);
    $this->assertContains('show-drops', $optionNames);
  }

  public function testAcknowledgeHasSignatureArgumentAndNoteOption(): void {
    $method = (new \ReflectionClass(CanvasMigrationVerifyCommands::class))->getMethod('acknowledge');
    $argNames = array_map(
      static fn (\ReflectionAttribute $a): string => $a->newInstance()->name,
      $method->getAttributes(Argument::class),
    );
    $optionNames = array_map(
      static fn (\ReflectionAttribute $a): string => $a->newInstance()->name,
      $method->getAttributes(Option::class),
    );
    $this->assertContains('signature', $argNames);
    $this->assertContains('note', $optionNames);
  }

}
