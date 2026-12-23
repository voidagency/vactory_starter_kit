<?php

namespace Drupal\Tests\vactory_nextprev\ExistingSite;

use Drupal\block\Entity\Block;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\user\UserInterface;

/**
 * The next/previous links block: placed by its form, read on pages.
 *
 * An administrator places the block from the block layout form (content
 * types listed by their label, taxonomy filters of each type), then a
 * visitor reads the pages of the chosen type: links to the previous and next
 * pages of the same type and language, none on other types.
 *
 * Characterization (Redmine #72292): written and passed on the code that
 * called node_type_get_names(), unchanged with getBundleInfo('node').
 *
 * @group vactory_nextprev
 */
class NextPreviousBlockTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_nextprev'];

  /**
   * Id of the block placed by the test.
   */
  protected string $blockId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->blockId = 'vsk_nextprev_' . strtolower($this->randomMachineName(8));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    Block::load($this->blockId)?->delete();
    parent::tearDown();
  }

  /**
   * The block form lists the content types, the pages show the links.
   */
  public function testPlacedBlockOnPages(): void {
    $theme = \Drupal::config('system.theme')->get('default');
    $this->logInByOneTimeLink($this->createUser([], NULL, TRUE));
    $this->drupalGet(Url::fromRoute('block.admin_add', [
      'plugin_id' => 'vactory_next_prev_block',
      'theme' => $theme,
    ]));
    $this->assertSession()->statusCodeEquals(200);

    // Content types, by label, sorted as core lists them.
    $options = [];
    foreach ($this->getSession()->getPage()->findAll('css', 'select[name="settings[content_type]"] option') as $option) {
      $options[$option->getValue()] = $option->getText();
    }
    $expected = ['' => '-None-'];
    foreach (\Drupal::entityTypeManager()->getStorage('node_type')->loadMultiple() as $id => $type) {
      $expected[$id] = $type->label();
    }
    $this->assertEqualsCanonicalizing($expected, $options);
    $this->assertSame(array_keys($expected), array_keys($options), 'Order of the content types.');
    // A taxonomy filter for the tags of pages.
    $this->assertSession()->fieldExists('settings[content_type_taxonomies][vactory_page][field_vactory_tags]');

    $this->submitForm([
      'id' => $this->blockId,
      'settings[content_type]' => 'vactory_page',
      'settings[previous_text]' => 'Previous page',
      'settings[next_text]' => 'Next page',
      'region' => 'content',
    ], 'Save block');
    $block = Block::load($this->blockId);
    $this->assertNotNull($block, 'Block placed.');
    $settings = $block->get('settings');
    $this->assertSame('vactory_page', $settings['content_type']);
    $this->assertSame(['field_vactory_tags' => 'empty'], $settings['content_type_taxonomies']);

    $this->getSession()->reset();
    $pages = [];
    foreach (['first', 'second', 'third'] as $name) {
      $pages[$name] = $this->createNode([
        'type' => 'vactory_page',
        'title' => 'Nextprev ' . $name . ' ' . $this->randomMachineName(6),
        'status' => 1,
        'moderation_state' => 'published',
      ]);
    }
    $this->assertSame(
      [$pages['first']->toUrl()->toString(), $pages['third']->toUrl()->toString()],
      $this->links($pages['second']),
    );
    $this->assertSame([$pages['first']->label(), $pages['third']->label()], $this->titles());
    // Newest page: previous link only.
    $this->assertSame([$pages['second']->toUrl()->toString()], $this->links($pages['third']));
  }

  /**
   * The href of the previous and next links on a page.
   *
   * @return string[]
   *   The links, previous first.
   */
  private function links(NodeInterface $page): array {
    $this->drupalGet($page->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $block = $this->getSession()->getPage()->find('css', '.next-prev-block');
    $this->assertNotNull($block, 'Next/previous block on the page.');
    return array_map(fn($link) => $link->getAttribute('href'), $block->findAll('css', 'a'));
  }

  /**
   * Titles of the linked pages on the current page.
   *
   * @return string[]
   *   The titles, previous first.
   */
  private function titles(): array {
    return array_map(fn($title) => trim($title->getText()), $this->getSession()->getPage()->findAll('css', '.next-prev-block a h6'));
  }

  /**
   * Logs in by the one-time link of core, without following the redirect.
   */
  private function logInByOneTimeLink(UserInterface $account): void {
    preg_match('#/user/reset/(\d+)/(\d+)/([^/?]+)#', user_pass_reset_url($account), $parts);
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    $this->drupalGet(Url::fromRoute('user.reset.login', [
      'uid' => $parts[1],
      'timestamp' => $parts[2],
      'hash' => $parts[3],
    ]));
    $client->followRedirects(TRUE);
  }

}
