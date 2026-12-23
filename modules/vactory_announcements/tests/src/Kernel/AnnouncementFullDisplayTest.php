<?php

namespace Drupal\Tests\vactory_announcements\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Full display of an announcement, with or without its contact details.
 *
 * The node preprocess encodes the phone and the e-mail of the full display.
 * It read the first value of both fields without checking them: an
 * announcement without phone or e-mail raised PHP warnings (Redmine #73044).
 *
 * @group vactory_announcements
 */
#[RunTestsInSeparateProcesses]
class AnnouncementFullDisplayTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * {@inheritdoc}
   *
   * Keys without schema remain (Redmine #71770, #1019); this test reads the
   * rendered node, not config.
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
    $this->installWithDependencies(['responsive_image', 'vactory_announcements']);
  }

  /**
   * Renders the full display of a node, as the node page does.
   *
   * A PHP warning fails the test: PHPUnit only reports it, and a site with
   * assertions enabled answers 500.
   */
  private function renderFull(Node $node): string {
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('node')
      ->view($node, 'full');
    // Warnings silenced with @ (Twig cache reads) are left to PHP.
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
      if (!(error_reporting() & $level)) {
        return FALSE;
      }
      throw new \ErrorException($message, 0, $level, $file, $line);
    }, E_WARNING);
    try {
      return (string) $this->container->get('renderer')->renderRoot($build);
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * An announcement without phone nor e-mail is displayed without them.
   */
  public function testFullDisplayWithoutContactDetails(): void {
    $node = Node::create([
      'type' => 'announcement',
      'title' => 'Announcement without contact',
    ]);
    $node->save();

    $html = $this->renderFull($node);

    $this->assertStringContainsString('Announcement without contact', $html);
    $this->assertStringNotContainsString('id="phone"', $html);
    $this->assertStringNotContainsString('id="mail"', $html);
  }

  /**
   * Phone and e-mail are displayed encoded, as before.
   */
  public function testFullDisplayWithContactDetails(): void {
    $node = Node::create([
      'type' => 'announcement',
      'title' => 'Announcement with contact',
      'field_vactory_phone' => '+212600000000',
      'field_vactory_email' => 'contact@example.com',
    ]);
    $node->save();

    $html = $this->renderFull($node);

    $this->assertStringContainsString(base64_encode('+212600000000'), $html);
    $this->assertStringContainsString(base64_encode('contact@example.com'), $html);
  }

}
