<?php

namespace Drupal\vactory_form_autosave\Services;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Form autosave service.
 */
class VactoryFormAutosaveManager {

  /**
   * Database connection service.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * Date time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * Config factory.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * {@inheritDoc}
   */
  public function __construct(Connection $database, TimeInterface $time, ?ConfigFactoryInterface $config_factory = NULL) {
    $this->database = $database;
    $this->time = $time;
    $this->configFactory = $config_factory ?? \Drupal::configFactory();
  }

  /**
   * Update form draft.
   */
  public function updateFormDraft($data, $form_id, AccountProxyInterface $account, $session_id = NULL) {
    $query = "SELECT * FROM {vactory_form_autosave_storage} where uid = :uid and form_id = :form_id";
    $query_params = [
      ':uid' => $account->id(),
      ':form_id' => $form_id,
    ];
    if ($account->isAnonymous()) {
      $query = "SELECT * FROM {vactory_form_autosave_storage} where session_id = :session_id and form_id = :form_id";
      unset($query_params[':uid']);
      $query_params[':session_id'] = $session_id;
    }
    $results = $this->database->query($query, $query_params)->fetchAll();
    if (empty($results)) {
      // Create new draft.
      $this->database->insert('vactory_form_autosave_storage')
        ->fields([
          'uid' => $account->id(),
          'form_id' => $form_id,
          'session_id' => $session_id,
          'data' => $data,
          'created' => $this->time->getCurrentTime(),
        ])
        ->execute();
      return 1;
    }

    // Update existing draft.
    $result = $results[0];
    $this->database->update('vactory_form_autosave_storage')
      ->fields([
        'data' => $data,
        'created' => $this->time->getCurrentTime(),
      ])
      ->condition('id', $result->id)
      ->execute();
    return 2;
  }

  /**
   * Get form draft by form ID, uid and session id.
   */
  public function getFormDraft($form_id, AccountProxyInterface $account, $session_id = NULL) {
    $data = FALSE;
    if (!empty($form_id)) {
      $query = "SELECT * FROM {vactory_form_autosave_storage} WHERE uid = :uid AND form_id = :form_id";
      $query_params = [
        ':uid' => $account->id(),
        ':form_id' => $form_id,
      ];
      if ($account->isAnonymous() && empty($session_id)) {
        return FALSE;
      }
      if ($account->isAnonymous()) {
        $query = "SELECT * FROM {vactory_form_autosave_storage} WHERE session_id = :session_id AND form_id = :form_id";
        unset($query_params[':uid']);
        $query_params[':session_id'] = $session_id;
      }
      $results = $this->database->query($query, $query_params)->fetchAll();
      if (!empty($results)) {
        $data = $results[0]->data;
      }
    }
    return $data;
  }

  /**
   * Purge the drafts older than a lifetime.
   *
   * @param int|string $lifetime
   *   The lifetime of a draft, in days. 0 or less keeps every draft.
   *
   * @return int
   *   The number of drafts deleted.
   */
  public function purgeFormDraft($lifetime) {
    $days = (int) $lifetime;
    if ($days <= 0) {
      return 0;
    }
    return (int) $this->database->delete('vactory_form_autosave_storage')
      ->condition('created', $this->time->getCurrentTime() - $days * 86400, '<')
      ->execute();
  }

  /**
   * Whether the settings put a form and an account under autosave.
   */
  public function isConcerned(string $form_id, AccountInterface $account): bool {
    // A form id is a machine name that fits the storage column.
    if ($account->isAnonymous() || !preg_match('/^[a-zA-Z0-9_-]{1,255}$/', $form_id)) {
      return FALSE;
    }
    $config = $this->configFactory->get('vactory_form_autosave.settings');
    $form_ids = $config->get('form_ids') ?? [];
    $listed = in_array($form_id, $form_ids, TRUE);
    $is_form_concerned = $config->get('policy') ? !$listed : $listed;
    $roles = array_filter($config->get('roles') ?? []);
    $is_user_concerned = $roles === [] || array_intersect($account->getRoles(), $roles) !== [];
    return $is_form_concerned && $is_user_concerned;
  }

  /**
   * Number of drafts stored for an account.
   */
  public function countDrafts(AccountInterface $account): int {
    return (int) $this->database->select('vactory_form_autosave_storage', 's')
      ->condition('uid', $account->id())
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}
