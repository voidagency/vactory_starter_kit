<?php

namespace Drupal\Tests\vactory_announcements\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\User;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Saving an announcement, with or without its display duration.
 *
 * The presave hook computes the unpublishing date from the display duration
 * (field_ad_display, a term with a number of days). The field is required in
 * the form only: an announcement saved by code without it (import,
 * migration, API) stopped on an error (Redmine #72857).
 *
 * @group vactory_announcements
 */
#[RunTestsInSeparateProcesses]
class AnnouncementPresaveTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * {@inheritdoc}
   *
   * Keys without schema remain (Redmine #71770, #1019); this test reads the
   * saved node, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    // The lazy_image formatter of vactory_core, used by the displays of the
    // module, loads responsive image styles; the profile installs the module.
    $this->installWithDependencies(['responsive_image', 'vactory_announcements']);
  }

  /**
   * An announcement without display duration is saved, never unpublished.
   */
  public function testSaveWithoutDisplayDuration(): void {
    $node = Node::create([
      'type' => 'announcement',
      'title' => 'Announcement without duration',
    ]);
    $node->save();

    $this->assertNotNull($node->id());
    $this->assertTrue($node->get('unpublish_on')->isEmpty());
  }

  /**
   * The unpublishing date is the creation date plus the display duration.
   */
  public function testSaveWithDisplayDuration(): void {
    $display = Term::create([
      'vid' => 'affichage_de_l_annonce',
      'name' => '30 days',
      'field_nombre_en_jours' => 30,
    ]);
    $display->save();
    $node = Node::create([
      'type' => 'announcement',
      'title' => 'Announcement for 30 days',
      'created' => 1700000000,
      'field_ad_display' => $display->id(),
    ]);
    $node->save();

    $this->assertEquals(1700000000 + 30 * 24 * 3600, $node->get('unpublish_on')->value);
  }

  /**
   * Publishing a never approved announcement notifies its owner once.
   *
   * The notification message names the display duration ("!period_validity"):
   * an announcement saved without it (import, migration, API) stopped on an
   * error at its first publication. The presave hook also read
   * field_already_approved without checking that it has a value
   * (Redmine #73044).
   */
  public function testFirstPublicationNotifiesOwner(): void {
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $owner = User::create(['name' => 'announcer', 'mail' => 'announcer@example.com']);
    $owner->save();
    $node = Node::create([
      'type' => 'announcement',
      'title' => 'Announcement to approve',
      'uid' => $owner->id(),
      'status' => 0,
    ]);
    $node->save();

    // Warnings silenced with @ (Twig cache reads) are left to PHP.
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
      if (!(error_reporting() & $level)) {
        return FALSE;
      }
      throw new \ErrorException($message, 0, $level, $file, $line);
    }, E_WARNING);
    try {
      $node->setPublished()->save();
      $node->setUnpublished()->save();
      $node->setPublished()->save();
    }
    finally {
      restore_error_handler();
    }

    $this->assertEquals(1, $node->get('field_already_approved')->value);
    $mails = $this->container->get('state')->get('system.test_mail_collector', []);
    $this->assertCount(1, $mails);
    $this->assertEquals('announcer@example.com', $mails[0]['to']);
  }

}
