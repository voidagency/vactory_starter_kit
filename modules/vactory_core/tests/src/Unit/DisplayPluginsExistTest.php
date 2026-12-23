<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Shipped form and view displays name widgets and formatters that exist.
 *
 * A component whose widget or formatter is not declared anywhere is kept in
 * the display, but Drupal does not use it: the field silently falls back to
 * another plugin, or is not rendered (Redmine #71163: "vcc" used
 * vcc_entity_reference_autocomplete, declared nowhere).
 *
 * ProfileDependencyContractsTest checks this on a site, for the enabled
 * modules only. This test reads the code instead, so it covers every module
 * of the profile: a plugin exists when a FieldWidget or FieldFormatter class
 * of the core, of a module or of a profile of the code base declares its id.
 *
 * @group vactory_core
 */
class DisplayPluginsExistTest extends UnitTestCase {

  /**
   * Every widget and formatter of the shipped displays is declared.
   */
  public function testDisplayPluginsExist(): void {
    $profile = dirname(__DIR__, 5);
    $declared = $this->declaredPlugins();
    $this->assertNotEmpty($declared['FieldWidget'], 'No widget found in the code base.');
    $this->assertNotEmpty($declared['FieldFormatter'], 'No formatter found in the code base.');

    $missing = [];
    $checked = 0;
    $files = new \RegexIterator(
      new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile, \FilesystemIterator::SKIP_DOTS)),
      '#/config/(install|optional)/core\.entity_(form|view)_display\.[^/]+\.yml$#',
      \RegexIterator::GET_MATCH
    );
    foreach ($files as $path => $match) {
      if (str_contains($path, '/vendor/') || str_contains($path, '/node_modules/')) {
        continue;
      }
      $kind = $match[2] === 'form' ? 'FieldWidget' : 'FieldFormatter';
      $display = Yaml::decode(file_get_contents($path)) ?: [];
      foreach ($display['content'] ?? [] as $component => $options) {
        if (empty($options['type'])) {
          continue;
        }
        $checked++;
        if (!isset($declared[$kind][$options['type']])) {
          $missing[] = substr($path, strlen($profile) + 1) . " | $component | {$options['type']}";
        }
      }
    }
    $this->assertGreaterThan(100, $checked, 'Shipped displays were scanned.');
    sort($missing);
    $this->assertSame([], $missing, 'Display components that name an undeclared widget or formatter: use an existing plugin, or hide the component.');
  }

  /**
   * Returns the ids of the widgets and formatters declared in the code base.
   *
   * @return array<string, array<string, true>>
   *   Ids keyed by plugin type (FieldWidget, FieldFormatter).
   */
  private function declaredPlugins(): array {
    $declared = ['FieldWidget' => [], 'FieldFormatter' => []];
    foreach (['core', 'modules', 'profiles'] as $directory) {
      if (!is_dir($this->root . '/' . $directory)) {
        continue;
      }
      $files = new \RegexIterator(
        new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)),
        '#/Plugin/Field/(FieldWidget|FieldFormatter)/.+\.php$#',
        \RegexIterator::GET_MATCH
      );
      foreach ($files as $path => $match) {
        // Annotation (id = "…") or attribute (#[FieldWidget(id: '…')]).
        preg_match_all('/\bid\s*=\s*"([^"]+)"|#\[Field(?:Widget|Formatter)\(\s*(?:id:\s*)?[\'"]([^\'"]+)[\'"]/', file_get_contents($path), $ids);
        foreach (array_filter(array_merge($ids[1], $ids[2])) as $id) {
          $declared[$match[1]][$id] = TRUE;
        }
      }
    }
    return $declared;
  }

}
