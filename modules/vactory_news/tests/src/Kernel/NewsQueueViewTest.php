<?php

namespace Drupal\Tests\vactory_news\Kernel;

use Drupal\entityqueue\Entity\EntitySubqueue;
use Drupal\node\Entity\Node;
use Drupal\Tests\vactory_core\Kernel\ModuleInstallTestBase;
use Drupal\user\Entity\User;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The news blocks list the content of their own entity queue only.
 *
 * The relationship of each block to its queue ("limit_queue") is shipped as
 * a list, the format of the schema of entityqueue (Redmine #73226). Checked
 * on the view installed by vactory_news, as "drush en" installs it.
 *
 * @group vactory_news
 */
#[RunTestsInSeparateProcesses]
class NewsQueueViewTest extends ModuleInstallTestBase {

  /**
   * The masonry block lists the news of its queue, not those of another one.
   */
  public function testBlockListsItsQueue(): void {
    $this->container->get('module_installer')->install(['vactory_news']);
    $this->container->get('current_user')->setAccount(User::load(1));

    $relationship = View::load('vactory_news')->getDisplay('block_masonry')['display_options']['relationships']['entityqueue_relationship'];
    $this->assertSame(['vactory_news_block_masonry'], $relationship['limit_queue']);

    $in_masonry = $this->createNews('In the masonry queue');
    $in_slider = $this->createNews('In the slider queue');
    $this->createNews('In no queue');
    EntitySubqueue::load('vactory_news_block_masonry')->addItem($in_masonry)->save();
    EntitySubqueue::load('vactory_news_slider_large')->addItem($in_slider)->save();

    $view = Views::getView('vactory_news');
    $view->setDisplay('block_masonry');
    $view->execute();
    $this->assertSame([(int) $in_masonry->id()], array_map(fn($row) => (int) $row->nid, $view->result));

    // The view depends on the queue it is limited to, read from the list.
    $view = View::load('vactory_news');
    $view->calculateDependencies();
    $this->assertContains('entityqueue.entity_queue.vactory_news_block_masonry', $view->getDependencies()['config']);
  }

  /**
   * Creates a published news.
   */
  protected function createNews(string $title): Node {
    $node = Node::create(['type' => 'vactory_news', 'title' => $title, 'status' => 1]);
    $node->save();
    return $node;
  }

}
