<?php

namespace Drupal\Tests\vactory_decoupled_search\Functional;

use Drupal\Core\Url;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Error handling of the search endpoints (Redmine #71831).
 *
 * A missing index or a failing search server must not answer 500: the search
 * answers an empty result or 503, and the error is logged.
 *
 * @group vactory_decoupled_search
 */
class SearchControllerErrorHandlingTest extends VactoryExistingSiteBase {

  /**
   * {@inheritDoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled_search',
    'search_api',
    'vactory_forums',
    'dblog',
  ];

  /**
   * The index is missing: empty 200 response and a log entry.
   */
  public function testMissingIndex(): void {
    $this->assertSearchWithoutIndex('default_content_index', 'vactory_decoupled_search.search_api_page');
  }

  /**
   * The query execution throws a Search API exception: 503 and a log entry.
   */
  public function testServerUnavailable(): void {
    $this->assertSearchWithFailingExecution('default_content_index', 'vactory_decoupled_search.search_api_page');
  }

  /**
   * The index is disabled: 503 response and a log entry.
   */
  public function testDisabledIndex(): void {
    $config_name = 'search_api.index.default_content_index';
    // The index may already be hidden by the site state: put it back for the
    // test, and hide it again at the end.
    $was_hidden = \Drupal::config($config_name)->isNew();
    if ($was_hidden) {
      $this->restoreConfig($config_name);
    }
    $index = $this->entityTypeManager()->getStorage('search_api_index')->load('default_content_index');
    $this->assertNotNull($index, 'The default_content_index index exists.');
    $was_enabled = $index->status();
    $last_log = $this->lastLogId();

    $index->setStatus(FALSE)->save();
    try {
      $response = $this->search('vactory_decoupled_search.search_api_page', 'disabledindex');
      $this->assertSame(503, $response['http'], 'A disabled index answers 503.');
      $this->assertSame(503, $response['body']['status'], 'The response body reports 503.');
      $this->assertSame([], $response['body']['resources'], 'No result is returned.');
      $this->assertSame(0, (int) $response['body']['count'], 'The count is 0.');
      $this->assertLogged($last_log, 'Cannot search on a disabled index');
    }
    finally {
      $index = $this->entityTypeManager()->getStorage('search_api_index')->load('default_content_index');
      $index->setStatus($was_enabled)->save();
      if ($was_hidden) {
        $this->hideConfig($config_name);
      }
    }
  }

  /**
   * The search server config is missing: 503 response and a log entry.
   */
  public function testMissingServer(): void {
    $config_name = 'search_api.server.default_server';
    $last_log = $this->lastLogId();
    $hidden = $this->hideConfig($config_name);
    try {
      $response = $this->search('vactory_decoupled_search.search_api_page', 'missingserver');
      $this->assertSame(503, $response['http'], 'A missing search server answers 503, not 500.');
      $this->assertSame(503, $response['body']['status'], 'The response body reports 503.');
      $this->assertSame([], $response['body']['resources'], 'No result is returned.');
      $this->assertSame(0, (int) $response['body']['count'], 'The count is 0.');
      $this->assertLogged($last_log, 'default_server');
    }
    finally {
      if ($hidden) {
        $this->restoreConfig($config_name);
      }
    }
  }

  /**
   * The forum search route handles a missing index and a failing execution.
   */
  public function testForumSearchErrors(): void {
    $this->assertSearchWithoutIndex('forum_content_index', 'vactory_forums.search_api_page');
    $this->assertSearchWithFailingExecution('forum_content_index', 'vactory_forums.search_api_page');
  }

  /**
   * Asserts the search answers an empty 200 response when the index is gone.
   */
  protected function assertSearchWithoutIndex(string $index_id, string $route): void {
    $config_name = 'search_api.index.' . $index_id;
    $last_log = $this->lastLogId();
    $hidden = $this->hideConfig($config_name);
    try {
      $response = $this->search($route, 'missingindex');
      $this->assertSame(200, $response['http'], 'A missing index answers 200, not 500.');
      $this->assertSame(200, $response['body']['status'], 'The response body reports 200.');
      $this->assertSame([], $response['body']['resources'], 'No result is returned.');
      $this->assertSame(0, (int) $response['body']['count'], 'The count is 0.');
      $this->assertLogged($last_log, $index_id);
    }
    finally {
      if ($hidden) {
        $this->restoreConfig($config_name);
      }
    }
  }

  /**
   * Asserts the search answers 503 when the query execution throws.
   *
   * The search server points at tables that do not exist: the database backend
   * throws a SearchApiException while executing the query, as an unreachable
   * search server does.
   */
  protected function assertSearchWithFailingExecution(string $index_id, string $route): void {
    $config_name = 'search_api.index.' . $index_id;
    // The index must exist for the query to reach the server: put it back
    // when the site state hides it, and hide it again at the end.
    $index_was_hidden = \Drupal::config($config_name)->isNew();
    if ($index_was_hidden) {
      $this->restoreConfig($config_name);
    }
    $last_log = $this->lastLogId();
    $original_tables = $this->breakServerTables($index_id);
    try {
      $response = $this->search($route, 'failingserver');
      $this->assertSame(503, $response['http'], 'A failing search execution answers 503, not 500.');
      $this->assertSame(503, $response['body']['status'], 'The response body reports 503.');
      $this->assertSame([], $response['body']['resources'], 'No result is returned.');
      $this->assertSame(0, (int) $response['body']['count'], 'The count is 0.');
      $this->assertLogged($last_log, sprintf('The search query on index "%s" failed', $index_id));
    }
    finally {
      $this->restoreServerTables($index_id, $original_tables);
      if ($index_was_hidden) {
        $this->hideConfig($config_name);
      }
    }
  }

  /**
   * Points the search server of an index at tables that do not exist.
   *
   * @return array|null
   *   The original server data of the index, NULL when there was none.
   */
  protected function breakServerTables(string $index_id): ?array {
    $store = \Drupal::keyValue('search_api_db.indexes');
    $original = $store->get($index_id);
    if (!$original) {
      return NULL;
    }
    $broken = $original;
    $broken['index_table'] = 'search_api_db_missing_index_table';
    foreach ($broken['field_tables'] as $name => $info) {
      $broken['field_tables'][$name]['table'] = 'search_api_db_missing_field_table';
    }
    $store->set($index_id, $broken);
    return $original;
  }

  /**
   * Restores the search server data of an index.
   */
  protected function restoreServerTables(string $index_id, ?array $original): void {
    if ($original === NULL) {
      return;
    }
    \Drupal::keyValue('search_api_db.indexes')->set($index_id, $original);
  }

  /**
   * Calls a search route and returns the HTTP status and the decoded body.
   */
  protected function search(string $route, string $term): array {
    $url = Url::fromRoute($route, [], ['query' => ['q' => $term]]);
    $this->drupalGet($this->baseUrl . $url->toString());
    $http = $this->getSession()->getStatusCode();
    $body = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertIsArray($body, 'The search answers a JSON object.');
    return ['http' => $http, 'body' => $body];
  }

  /**
   * Renames a config so the entity it holds cannot be loaded.
   *
   * @return bool
   *   TRUE when the config was renamed, FALSE when it was already absent.
   */
  protected function hideConfig(string $config_name): bool {
    if (\Drupal::config($config_name)->isNew()) {
      return FALSE;
    }
    \Drupal::configFactory()->rename($config_name, $config_name . '_hidden');
    $this->resetEntityCaches();
    return TRUE;
  }

  /**
   * Restores a config renamed by hideConfig().
   */
  protected function restoreConfig(string $config_name): void {
    $hidden = $config_name . '_hidden';
    if (\Drupal::config($hidden)->isNew()) {
      return;
    }
    \Drupal::configFactory()->rename($hidden, $config_name);
    $this->resetEntityCaches();
  }

  /**
   * Resets the config entity storages used by the search.
   */
  protected function resetEntityCaches(): void {
    $this->entityTypeManager()->getStorage('search_api_index')->resetCache();
    $this->entityTypeManager()->getStorage('search_api_server')->resetCache();
  }

  /**
   * The entity type manager of the test process.
   */
  protected function entityTypeManager() {
    return \Drupal::entityTypeManager();
  }

  /**
   * Id of the last dblog entry.
   */
  protected function lastLogId(): int {
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('dblog'), 'The dblog module is installed to read the log.');
    return (int) \Drupal::database()->query('SELECT MAX(wid) FROM {watchdog}')->fetchField();
  }

  /**
   * Asserts a message was logged by the search controller since $last_log.
   */
  protected function assertLogged(int $last_log, string $needle): void {
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('dblog'), 'The dblog module is installed to read the log.');
    $rows = \Drupal::database()->select('watchdog', 'w')
      ->fields('w', ['message', 'variables'])
      ->condition('wid', $last_log, '>')
      ->condition('type', 'vactory_decoupled_search')
      ->execute()
      ->fetchAll();
    $messages = [];
    foreach ($rows as $row) {
      $variables = $row->variables ? unserialize($row->variables) : [];
      $messages[] = strtr($row->message, $variables);
    }
    $found = FALSE;
    foreach ($messages as $message) {
      if (str_contains($message, $needle)) {
        $found = TRUE;
      }
    }
    $this->assertTrue($found, sprintf('A log entry mentions "%s". Logged: %s', $needle, implode(' | ', $messages)));
  }

}
