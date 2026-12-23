<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Tests\vactory_core\Kernel\ModuleInstallTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use Drupal\vactory_decoupled\Controller\UserInfo;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The profile of an account, without the name fields of vactory_user.
 *
 * The module read field_first_name and field_last_name, optional
 * fields of vactory_user that it does not declare: on a site without them,
 * the profile of the account (userinfo, claims of the token) and the author
 * of a content (internal_user) ended in "Field field_first_name is unknown"
 * (Redmine #73183). Without the fields, the names are empty.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class AccountNameFieldsTest extends ModuleInstallTestBase {

  /**
   * The account.
   */
  protected User $account;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // As "drush en vactory_decoupled": its declared dependencies only.
    $this->container->get('module_installer')->install(['vactory_decoupled']);
    $this->assertFalse($this->container->get('module_handler')->moduleExists('vactory_user'));
    $this->account = User::create(['name' => 'jane', 'mail' => 'jane@example.test', 'status' => 1]);
    $this->account->save();
  }

  /**
   * The userinfo answer: the display name, no first or last name.
   */
  public function testUserInfo(): void {
    $this->container->get('current_user')->setAccount($this->account);
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(UserInfo::class);
    $data = json_decode($controller->handle()->getContent(), TRUE);
    $this->assertSame('jane', $data['full_name']);
    $this->assertSame('', $data['first_name']);
    $this->assertSame('', $data['last_name']);
    $this->assertEquals($this->account->id(), $data['sub']);
  }

  /**
   * The author of a content: the display name, no first or last name.
   */
  public function testInternalUser(): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $node = Node::create(['type' => 'page', 'title' => 'Page', 'uid' => $this->account->id()]);
    $node->save();
    $author = $node->get('internal_user')->getValue()[0]['uid'];
    $this->assertSame('jane', $author['full_name']);
    $this->assertSame('', $author['first_name']);
    $this->assertSame('', $author['last_name']);
    $this->assertNull($author['picture']);
  }

}
