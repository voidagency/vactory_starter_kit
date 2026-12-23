<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\vactory_core\Drush\Commands\LinkUriFixCommands;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drush vactory:link-uri-fix: link values stored without a scheme.
 *
 * Values are written in SQL, as older sites stored them, then the command is
 * run as Drush builds it (create() with the container), first with
 * --dry-run, then for real (Redmine #72349).
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class LinkUriFixCommandsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'link',
    'entity_test',
    'menu_link_content',
  ];

  /**
   * Tables of the field: data, then revisions.
   */
  private const TABLES = [
    'entity_test_rev__field_cta',
    'entity_test_rev_revision__field_cta',
  ];

  /**
   * Stored value => value expected after the command.
   */
  private const VALUES = [
    '/fr/ma-page' => 'internal:/fr/ma-page',
    '?page=2' => 'internal:?page=2',
    '#ancre' => 'internal:#ancre',
    'www.example.com' => 'https://www.example.com',
    'example.com/page' => 'https://example.com/page',
    'rdv.example.co.uk' => 'rdv.example.co.uk',
    'rapport.final.pdf' => 'rapport.final.pdf',
    '/fr/page?t=a:b' => 'internal:/fr/page?t=a:b',
    'www.example.com/x?t=a:b' => 'https://www.example.com/x?t=a:b',
    'page.html' => 'page.html',
    'fr/ma-page' => 'fr/ma-page',
    'internal:/deja-bon' => 'internal:/deja-bon',
    'https://www.example.com/ok' => 'https://www.example.com/ok',
  ];

  /**
   * Entity id => stored value.
   *
   * @var string[]
   */
  private array $ids = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_rev');
    $this->installEntitySchema('menu_link_content');
    FieldStorageConfig::create([
      'field_name' => 'field_cta',
      'entity_type' => 'entity_test_rev',
      'type' => 'link',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_cta',
      'entity_type' => 'entity_test_rev',
      'bundle' => 'entity_test_rev',
    ])->save();
    foreach (array_keys(self::VALUES) as $value) {
      $entity = EntityTestRev::create(['field_cta' => ['uri' => 'internal:/placeholder']]);
      $entity->save();
      $this->ids[$entity->id()] = $value;
      // An older revision keeps the same value: both tables are fixed.
      $entity->setNewRevision();
      $entity->save();
      foreach (self::TABLES as $table) {
        $this->container->get('database')->update($table)
          ->fields(['field_cta_uri' => $value])
          ->condition('entity_id', $entity->id())
          ->execute();
      }
    }
  }

  /**
   * The base field "link" of menu links: shared data and revision tables.
   */
  public function testMenuLinkBaseField(): void {
    $link = MenuLinkContent::create([
      'title' => 'Lien',
      'menu_name' => 'main',
      'link' => ['uri' => 'internal:/placeholder'],
    ]);
    $link->save();
    foreach (['menu_link_content_data', 'menu_link_content_field_revision'] as $table) {
      $this->container->get('database')->update($table)
        ->fields(['link__uri' => '/fr/contact'])
        ->condition('id', $link->id())
        ->execute();
    }
    $command = LinkUriFixCommands::create($this->container);
    $rows = array_filter(
      $command->linkUriFix(['dry-run' => TRUE])->getArrayCopy(),
      static fn (array $row): bool => $row['entity_type'] === 'menu_link_content',
    );
    $this->assertCount(2, $rows);

    $command->linkUriFix(['dry-run' => FALSE]);
    foreach (['menu_link_content_data', 'menu_link_content_field_revision'] as $table) {
      $value = $this->container->get('database')->select($table, 't')
        ->fields('t', ['link__uri'])
        ->condition('id', $link->id())
        ->execute()
        ->fetchField();
      $this->assertSame('internal:/fr/contact', $value, $table);
    }
  }

  /**
   * The dry run lists the values and changes nothing; the run fixes them.
   */
  public function testDryRunThenFix(): void {
    $command = LinkUriFixCommands::create($this->container);

    $rows = $command->linkUriFix(['dry-run' => TRUE])->getArrayCopy();
    foreach ($this->ids as $value) {
      $this->assertSame($value, $this->valueOf($value, 'entity_test_rev__field_cta'));
    }
    // Every value without a scheme, in the data table and in two revisions
    // of the revision table.
    $this->assertCount((count(self::VALUES) - 2) * 3, $rows);
    $categories = array_count_values(array_column($rows, 'category'));
    $this->assertSame(4 * 3, $categories[LinkUriFixCommands::INTERNAL]);
    $this->assertSame(3 * 3, $categories[LinkUriFixCommands::EXTERNAL]);
    $this->assertSame(4 * 3, $categories[LinkUriFixCommands::MANUAL]);

    $command->linkUriFix(['dry-run' => FALSE]);
    foreach (self::TABLES as $table) {
      foreach (self::VALUES as $stored => $expected) {
        $this->assertSame($expected, $this->valueOf($stored, $table), "$table: $stored");
      }
    }
    // The entity API reads the fixed value.
    $id = array_search('/fr/ma-page', $this->ids, TRUE);
    $this->assertSame('internal:/fr/ma-page', EntityTestRev::load($id)->get('field_cta')->uri);
  }

  /**
   * Returns the value of a table for the entity created with a value.
   */
  private function valueOf(string $stored, string $table): string {
    $id = array_search($stored, $this->ids, TRUE);
    $values = $this->container->get('database')->select($table, 't')
      ->fields('t', ['field_cta_uri'])
      ->condition('entity_id', $id)
      ->distinct()
      ->execute()
      ->fetchCol();
    $this->assertCount(1, $values, "$table: one value for $stored");
    return reset($values);
  }

}
