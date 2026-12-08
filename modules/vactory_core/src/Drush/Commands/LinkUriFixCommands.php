<?php

namespace Drupal\vactory_core\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Fixes link field values stored without a scheme (Redmine #72349).
 *
 * A link field value such as "/fr/page" (instead of "internal:/fr/page") is
 * accepted by older Drupal versions. In Drupal 11, the JSON:API resource
 * that contains it answers 500 (resolvable_uri) and its edit form shows
 * "Undefined array key 1".
 */
final class LinkUriFixCommands extends DrushCommands {

  /**
   * Path of the site: gets the "internal:" scheme.
   */
  public const INTERNAL = 'internal';

  /**
   * Host name without scheme: gets "https://".
   */
  public const EXTERNAL = 'external';

  /**
   * Anything else: listed, never changed.
   */
  public const MANUAL = 'manual';

  /**
   * Constructs a LinkUriFixCommands object.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly Connection $database,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('entity_field.manager'),
      $container->get('database'),
      $container->get('cache_tags.invalidator'),
    );
  }

  /**
   * Fixes link field values stored without a scheme.
   *
   * A path of the site ("/…", "?…", "#…") gets "internal:"; a host name
   * ("www.example.com", "example.com/page") gets "https://"; any other value
   * is listed as manual and left as is.
   *
   * @command vactory:link-uri-fix
   * @option dry-run List the values and their fix, change nothing.
   * @field-labels
   *   entity_type: Entity type
   *   field: Field
   *   table: Table
   *   id: ID
   *   revision: Revision
   *   value: Value
   *   category: Category
   *   fix: Fix
   * @usage drush vactory:link-uri-fix --dry-run
   *   Lists the link values without a scheme and their fix.
   * @usage drush vactory:link-uri-fix
   *   Fixes them; then run drush cr.
   */
  public function linkUriFix(
    array $options = [
      'dry-run' => FALSE,
      'format' => 'table',
    ],
  ): RowsOfFields {
    $rows = [];
    foreach ($this->linkColumns() as $column) {
      foreach ($this->valuesWithoutScheme($column) as $record) {
        $rows[] = $this->row($column, $record);
      }
    }
    $this->summarize($rows, !empty($options['dry-run']));
    if (empty($options['dry-run'])) {
      $this->apply($rows);
    }
    foreach ($rows as &$row) {
      unset($row['_column']);
    }
    unset($row);
    return new RowsOfFields($rows);
  }

  /**
   * Returns the category of a value without a scheme.
   *
   * @param string $value
   *   The stored value.
   *
   * @return string
   *   self::INTERNAL, self::EXTERNAL or self::MANUAL.
   */
  public static function category(string $value): string {
    if (preg_match('/^[\/?#]/', $value)) {
      return self::INTERNAL;
    }
    if (!preg_match('/\s/', $value) && self::isHostName($value)) {
      return self::EXTERNAL;
    }
    return self::MANUAL;
  }

  /**
   * Tells whether a value starts with a host name.
   *
   * A host name: "www." first, or a domain followed by a path. A bare name
   * such as "page.html", "rapport.final.pdf" or "sub.example.com" is not
   * recognized: it is listed to be fixed by hand.
   *
   * @param string $value
   *   The stored value, without whitespace.
   *
   * @return bool
   *   TRUE for a host name.
   */
  private static function isHostName(string $value): bool {
    $label = '[a-z0-9](?:[a-z0-9-]*[a-z0-9])?';
    $patterns = [
      '/^www\.' . $label . '(?:\.' . $label . ')*\.[a-z]{2,24}(?:[\/?#]|$)/i',
      '/^' . $label . '(?:\.' . $label . ')*\.[a-z]{2,24}[\/?#]/i',
    ];
    foreach ($patterns as $pattern) {
      if (preg_match($pattern, $value)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns the fixed value, or NULL for a manual value.
   *
   * @param string $value
   *   The stored value.
   *
   * @return string|null
   *   The value with its scheme.
   */
  public static function fix(string $value): ?string {
    return match (self::category($value)) {
      self::INTERNAL => 'internal:' . $value,
      self::EXTERNAL => 'https://' . $value,
      default => NULL,
    };
  }

  /**
   * Returns the uri columns of all link fields stored in SQL.
   *
   * @return array[]
   *   Items with entity_type, field, table, uri, id and revision (or NULL).
   */
  private function linkColumns(): array {
    $columns = [];
    foreach ($this->entityFieldManager->getFieldMapByFieldType('link') as $entity_type_id => $fields) {
      $storage = $this->entityTypeManager->getStorage($entity_type_id);
      if (!$storage instanceof SqlEntityStorageInterface) {
        continue;
      }
      $definitions = $this->entityFieldManager->getFieldStorageDefinitions($entity_type_id);
      foreach (array_keys($fields) as $field_name) {
        if (isset($definitions[$field_name])) {
          $columns = array_merge($columns, $this->fieldColumns($storage, $definitions[$field_name]));
        }
      }
    }
    return $columns;
  }

  /**
   * Returns the uri columns of one link field (data and revision tables).
   *
   * @param \Drupal\Core\Entity\Sql\SqlEntityStorageInterface $storage
   *   The storage of the entity type.
   * @param \Drupal\Core\Field\FieldStorageDefinitionInterface $definition
   *   The field storage definition.
   *
   * @return array[]
   *   Items as linkColumns() returns them.
   */
  private function fieldColumns(SqlEntityStorageInterface $storage, FieldStorageDefinitionInterface $definition): array {
    $mapping = $storage->getTableMapping();
    $entity_type = $this->entityTypeManager->getDefinition($definition->getTargetEntityTypeId());
    $base = [
      'entity_type' => $entity_type->id(),
      'field' => $definition->getName(),
      'uri' => $mapping->getFieldColumnName($definition, 'uri'),
    ];
    if ($mapping->requiresDedicatedTableStorage($definition)) {
      $tables = [$mapping->getDedicatedDataTableName($definition)];
      if ($entity_type->isRevisionable()) {
        $tables[] = $mapping->getDedicatedRevisionTableName($definition);
      }
      $id = 'entity_id';
      $revision = $entity_type->isRevisionable() ? 'revision_id' : NULL;
    }
    else {
      $tables = $mapping->getAllFieldTableNames($definition->getName());
      $id = $entity_type->getKey('id');
      $revision = $entity_type->getKey('revision') ?: NULL;
    }
    $columns = [];
    foreach (array_unique($tables) as $table) {
      if (!$this->database->schema()->tableExists($table)) {
        continue;
      }
      $has_revision = $revision && $this->database->schema()->fieldExists($table, $revision);
      $columns[] = $base + [
        'table' => $table,
        'id' => $id,
        'revision' => $has_revision ? $revision : NULL,
      ];
    }
    return $columns;
  }

  /**
   * Reads the values without a scheme of one column.
   *
   * @param array $column
   *   An item of linkColumns().
   *
   * @return object[]
   *   Records with id, revision (or NULL) and value.
   */
  private function valuesWithoutScheme(array $column): array {
    $query = $this->database->select($column['table'], 't');
    $query->addField('t', $column['id'], 'id');
    if ($column['revision']) {
      $query->addField('t', $column['revision'], 'revision');
    }
    $query->addField('t', $column['uri'], 'value');
    // No scheme: no ":" at all, or a path of the site or a "www." host name
    // that contains one further on ("/fr/page?t=a:b").
    $uri = 't.' . $column['uri'];
    $query->condition($query->orConditionGroup()
      ->condition($uri, '%:%', 'NOT LIKE')
      ->condition($uri, '/%', 'LIKE')
      ->condition($uri, '?%', 'LIKE')
      ->condition($uri, '#%', 'LIKE')
      ->condition($uri, 'www.%', 'LIKE'));
    $query->condition($uri, '', '<>');
    $query->orderBy('t.' . $column['id']);
    return $query->execute()->fetchAll();
  }

  /**
   * Builds one output row.
   *
   * @param array $column
   *   An item of linkColumns().
   * @param object $record
   *   A record of valuesWithoutScheme().
   *
   * @return array
   *   The row, with the column (key "_column") for apply().
   */
  private function row(array $column, object $record): array {
    return [
      'entity_type' => $column['entity_type'],
      'field' => $column['field'],
      'table' => $column['table'],
      'id' => $record->id,
      'revision' => $record->revision ?? '',
      'value' => $record->value,
      'category' => self::category($record->value),
      'fix' => self::fix($record->value) ?? '',
      '_column' => $column,
    ];
  }

  /**
   * Logs the count of values per category.
   *
   * @param array[] $rows
   *   Rows of row().
   * @param bool $dry_run
   *   Whether nothing is written.
   */
  private function summarize(array $rows, bool $dry_run): void {
    $counts = array_count_values(array_column($rows, 'category')) + [
      self::INTERNAL => 0,
      self::EXTERNAL => 0,
      self::MANUAL => 0,
    ];
    $this->logger()?->notice(dt('@mode: @internal path(s) of the site (internal:), @external host name(s) (https://), @manual to fix by hand (not changed). Rows count the data and the revision tables.', [
      '@mode' => $dry_run ? 'Dry run' : 'Fixed',
      '@internal' => $counts[self::INTERNAL],
      '@external' => $counts[self::EXTERNAL],
      '@manual' => $counts[self::MANUAL],
    ]));
  }

  /**
   * Writes the fixes, then invalidates the caches of the changed entities.
   *
   * @param array[] $rows
   *   Rows of row(), with their "_column" key.
   */
  private function apply(array $rows): void {
    $changed = [];
    foreach ($rows as $row) {
      $column = $row['_column'];
      if ($row['fix'] === '') {
        continue;
      }
      $update = $this->database->update($column['table'])
        ->fields([$column['uri'] => $row['fix']])
        ->condition($column['id'], $row['id'])
        ->condition($column['uri'], $row['value']);
      if ($column['revision']) {
        $update->condition($column['revision'], $row['revision']);
      }
      $update->execute();
      $changed[$row['entity_type']][$row['id']] = $row['id'];
    }
    foreach ($changed as $entity_type_id => $ids) {
      $this->entityTypeManager->getStorage($entity_type_id)->resetCache(array_values($ids));
      $tags = [$entity_type_id . '_list'];
      foreach ($ids as $id) {
        $tags[] = $entity_type_id . ':' . $id;
      }
      $this->cacheTagsInvalidator->invalidateTags($tags);
    }
    if ($changed) {
      $this->logger()?->notice(dt('Run drush cr to rebuild the caches.'));
    }
  }

}
