<?php

namespace Drupal\Tests\vactory_decoupled_cross_content\ExistingSite;

use Drupal\Core\Cache\Cache;
use Drupal\taxonomy\Entity\Vocabulary;

/**
 * Hook_vactory_cross_content_query_alter() in the resource of a node.
 *
 * The test module excludes the nodes set in the state for the bundle of the
 * current node, and adds a cache tag. The collection is read as the front
 * reads it: the JSON:API resource of the node, anonymous (Redmine #72289).
 *
 * @group vactory_decoupled
 */
class CrossContentQueryAlterTest extends CrossContentTestBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'vactory_cross_content',
    'vactory_decoupled_cross_content',
    'vactory_decoupled_cross_content_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::state()->delete('vactory_decoupled_cross_content_test.excluded');
    parent::tearDown();
  }

  /**
   * The condition set by the hook filters the nodes sharing the terms.
   */
  public function testHookFiltersNodesSharingTerms(): void {
    $this->exclude($this->others[0]);
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $this->assertSame([$this->others[1]], $this->resourceNids($current, $this->langcode()));
  }

  /**
   * The hook filters the nodes that complete the collection too.
   */
  public function testHookFiltersCompletingNodes(): void {
    $term = $this->createTerm(Vocabulary::load($this->term->bundle()));
    $values = ['field_' . $this->bundle => $term->id()];
    $kept = (int) $this->createRelatedNode('VDCC other term', $values)->id();
    $dropped = (int) $this->createRelatedNode('VDCC dropped', $values)->id();
    $this->exclude($this->others[0], $dropped);
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $expected = self::sorted($kept, $this->others[1]);
    $this->assertSame($expected, $this->resourceNids($current, $this->langcode()));
  }

  /**
   * The hook filters the nodes of the terms set on the content type.
   */
  public function testHookFiltersNodesOfTypeTerms(): void {
    $type = \Drupal::entityTypeManager()->getStorage('node_type')->load($this->bundle);
    $type->setThirdPartySetting('vactory_cross_content', 'taxonomy_field', 'none')
      ->setThirdPartySetting('vactory_cross_content', 'terms', [$this->term->id()])
      ->save();
    $this->exclude($this->others[1]);
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $this->assertSame([$this->others[0]], $this->resourceNids($current, $this->langcode()));
  }

  /**
   * A hook that sets no condition leaves the collection unchanged.
   */
  public function testHookWithoutConditionChangesNothing(): void {
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $this->assertSame($this->others, $this->resourceNids($current, $this->langcode()));
  }

  /**
   * The related contents chosen on the node are not passed to the hook.
   *
   * As in the patch the projects applied: the hook alters the queries of the
   * nodes by terms only.
   */
  public function testRelatedContentNotAltered(): void {
    $this->exclude($this->others[0]);
    $current = self::node($this->current);
    $current->set('field_contenu_lie', implode(' ', $this->others))->save();
    $this->addCrossContentParagraph($current);

    $this->assertSame($this->others, $this->resourceNids($current, $this->langcode()));
  }

  /**
   * A cache tag added by the hook invalidates the cached resource.
   *
   * The hook excludes a node; the exclusion is lifted and the tag of the hook
   * invalidated: the next anonymous response lists the node again.
   */
  public function testCacheTagOfHookReachesResponse(): void {
    $this->exclude($this->others[0]);
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);
    $this->assertSame([$this->others[1]], $this->resourceNids($current, $this->langcode()));
    $this->assertSame([$this->others[1]], $this->resourceNids($current, $this->langcode()));
    $this->assertSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));

    \Drupal::state()->delete('vactory_decoupled_cross_content_test.excluded');
    Cache::invalidateTags(['vactory_decoupled_cross_content_test']);

    $this->assertSame($this->others, $this->resourceNids($current, $this->langcode()));
  }

  /**
   * Makes the test hook exclude nodes for the bundle of the test.
   */
  private function exclude(int ...$nids): void {
    \Drupal::state()->set('vactory_decoupled_cross_content_test.excluded', [$this->bundle => $nids]);
  }

  /**
   * The language of the nodes of the base class.
   */
  private function langcode(): string {
    return self::node($this->current)->language()->getId();
  }

}
