<?php

namespace Drupal\Tests\vactory_admin_hardening\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The translation pages of an account and of a node, over HTTP.
 *
 * Redmine #73586. The requests go through the HTTP kernel, on the routes of
 * content_translation.
 *
 * @group vactory_admin_hardening
 */
#[RunTestsInSeparateProcesses]
class UserTranslationAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'language',
    'content_translation',
    'vactory_admin_hardening',
  ];

  /**
   * Permissions of the translator role, as a site gives them to an editor.
   */
  private const TRANSLATOR_PERMISSIONS = [
    'translate any entity',
    'access user profiles',
    'access content',
  ];

  /**
   * An administrator, with a French translation of its account.
   *
   * @var \Drupal\user\UserInterface
   */
  protected UserInterface $admin;

  /**
   * A translator: translation permissions, no "administer users".
   *
   * @var \Drupal\user\UserInterface
   */
  protected UserInterface $translator;

  /**
   * A node of the administrator, with a French translation.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'filter', 'node', 'language', 'content_translation']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $manager = $this->container->get('content_translation.manager');
    $manager->setEnabled('user', 'user', TRUE);
    $manager->setEnabled('node', 'page', TRUE);
    // The entity types gain their translation links.
    $this->container->get('entity_type.manager')->clearCachedDefinitions();

    User::create(['uid' => 0, 'name' => ''])->save();
    // Not uid 1: an administrator role, as on a site.
    $this->createUser([], 'placeholder');
    $this->admin = $this->createUser([
      'administer users',
      'translate any entity',
      'access user profiles',
      'access content',
      'bypass node access',
    ], 'admin');
    $this->admin->addTranslation('fr', ['name' => 'admin'])->save();
    $this->translator = $this->createUser(self::TRANSLATOR_PERMISSIONS, 'translator');
    $this->translator->addTranslation('fr', ['name' => 'translator'])->save();

    $this->node = Node::create([
      'type' => 'page',
      'title' => 'Page',
      'uid' => $this->admin->id(),
      'status' => 1,
      'langcode' => 'en',
    ]);
    $this->node->save();
    $this->node->addTranslation('fr', ['title' => 'Page FR'])->save();
  }

  /**
   * A translator cannot open the translation pages of an administrator.
   */
  public function testTranslatorDeniedOnOtherAccount(): void {
    $other = $this->createUser([], 'other');
    ConfigurableLanguage::createFromLangcode('de')->save();
    $uid = $this->admin->id();
    $this->assertSame(403, $this->get("/user/$uid/translations/add/en/de", $this->translator), 'Add');
    $this->assertSame(403, $this->get("/user/$uid/translations/edit/fr", $this->translator), 'Edit');
    $this->assertSame(403, $this->get("/user/$uid/translations/delete/fr", $this->translator), 'Delete');
    // Any other account, not only an administrator.
    $this->assertSame(403, $this->get('/user/' . $other->id() . '/translations/add/en/fr', $this->translator), 'Add, simple account');
  }

  /**
   * The translator still adds and deletes a translation of its own account.
   *
   * Editing its own translation is refused by core already: an account that
   * may update the entity goes through its edit form. The user entity has no
   * delete form, so core does not apply that rule to the delete page.
   */
  public function testTranslatorOwnAccount(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $uid = $this->translator->id();
    $this->assertSame(200, $this->get("/user/$uid/translations/add/en/de", $this->translator), 'Add');
    $this->assertSame(403, $this->get("/user/$uid/translations/edit/fr", $this->translator), 'Edit, refused by core');
    $this->assertSame(200, $this->get("/user/$uid/translations/delete/fr", $this->translator), 'Delete');
  }

  /**
   * An administrator adds and deletes a translation of any account, as before.
   *
   * Edit stays refused by core, as for any account that may update the entity.
   */
  public function testAdministrator(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $uid = $this->translator->id();
    $this->assertSame(200, $this->get("/user/$uid/translations/add/en/de", $this->admin), 'Add');
    $this->assertSame(403, $this->get("/user/$uid/translations/edit/fr", $this->admin), 'Edit, refused by core');
    $this->assertSame(200, $this->get("/user/$uid/translations/delete/fr", $this->admin), 'Delete');
    $this->assertSame(404, $this->get('/user/999999/translations/add/en/de', $this->admin), 'Unknown account');
  }

  /**
   * The translation pages of a node do not change.
   */
  public function testNodeUnchanged(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $nid = $this->node->id();
    $this->assertSame(200, $this->get("/node/$nid/translations/add/en/de", $this->translator), 'Add');
    $this->assertSame(200, $this->get("/node/$nid/translations/edit/fr", $this->translator), 'Edit');
    $this->assertSame(200, $this->get("/node/$nid/translations/delete/fr", $this->translator), 'Delete');
  }

  /**
   * Without the module, core lets the translator in: the defect it closes.
   */
  public function testWithoutModule(): void {
    $this->container->get('module_installer')->uninstall(['vactory_admin_hardening']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    $uid = $this->admin->id();
    $this->assertSame(200, $this->get("/user/$uid/translations/add/en/de", $this->translator), 'Add');
    $this->assertSame(200, $this->get("/user/$uid/translations/edit/fr", $this->translator), 'Edit');
    $this->assertSame(200, $this->get("/user/$uid/translations/delete/fr", $this->translator), 'Delete');
  }

  /**
   * Requests an address as an account and returns the status.
   */
  private function get(string $path, AccountInterface $account): int {
    $this->container->get('router.builder')->rebuild();
    $this->container->get('current_user')->setAccount($account);
    return $this->container->get('http_kernel')->handle(Request::create($path))->getStatusCode();
  }

}
