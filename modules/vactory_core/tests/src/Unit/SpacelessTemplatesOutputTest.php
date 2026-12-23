<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Utility\Html;
use Drupal\Core\Template\Attribute;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Checks the markup of the templates that applied the "spaceless" filter.
 *
 * The filter, removed in Twig 4, took out the whitespace between the tags of
 * four templates; whitespace control now does it (Redmine #73148). The markup
 * expected here is the one the filter produced, but for the answer of a FAQ
 * item, now rendered as given: the filter also took out the spaces between
 * the tags of the answer ("<b>x</b> <i>y</i>" became "<b>x</b><i>y</i>").
 *
 * @group vactory_core
 */
class SpacelessTemplatesOutputTest extends UnitTestCase {

  /**
   * The template renders the markup the "spaceless" filter produced.
   */
  #[DataProvider('templates')]
  public function testMarkup(string $template, array $variables, string $expected): void {
    $profile = dirname(__DIR__, 5);
    $twig = new Environment(new FilesystemLoader($profile . '/modules'), ['autoescape' => FALSE]);
    $twig->addFilter(new TwigFilter('clean_class', [Html::class, 'getClass']));
    $twig->addFilter(new TwigFilter('t', fn ($string) => $string));
    $twig->addFunction(new TwigFunction('attach_library', fn () => NULL));
    $this->assertSame($expected, $twig->render($template, $variables));
  }

  /**
   * Templates, their variables and the markup expected.
   */
  public static function templates(): array {
    $flag = new class() {

      /**
       * The flag identifier.
       */
      public function id(): string {
        return 'favorite';
      }

    };
    $node = new class() {

      /**
       * The flagged entity identifier.
       */
      public function id(): string {
        return '7';
      }

    };
    return [
      'academy, flag' => [
        'vactory_academy/templates/favorite-link.html.twig',
        ['action' => 'flag', 'flag' => $flag, 'flaggable' => $node, 'attributes' => new Attribute(['href' => '/f'])],
        '<div class="flag flag-favorite js-flag-favorite-7 action-flag"><a href="/f" rel="nofollow" class="favorite-course d-flex justify-content-end align-items-center mr-3">Ajouter à ma liste des favoris </a></div>',
      ],
      'academy, unflag' => [
        'vactory_academy/templates/favorite-link.html.twig',
        ['action' => 'unflag', 'flag' => $flag, 'flaggable' => $node, 'attributes' => new Attribute()],
        '<div class="flag flag-favorite js-flag-favorite-7 action-unflag"><a rel="nofollow" class="favorite-course active d-flex justify-content-end align-items-center mr-3">Retirer de la liste des favoris </a></div>',
      ],
      'faq' => [
        'vactory_faq/templates/accordion.html.twig',
        [
          'id' => 'faq',
          'items' => [
            ['question' => 'Q 1 ?', 'answer' => '<p>A <b>1</b></p>'],
            ['question' => 'Q2', 'answer' => 'A2'],
          ],
        ],
        "\n" . '<div class="accordion accordion--faq" id="faq"><div class="accordion-item"><div class="accordion-header" id="headingfaq1"><h3 class="mb-0"><button type="button" class="btn btn-link" data-toggle="collapse" data-target="#faq1" aria-expanded="false" aria-controls="faq1">
              Q 1 ?
            </button></h3></div><div id="faq1" class="collapse" aria-labelledby="headingfaq1" data-parent="#faq"><div class="accordion-body"><p>A <b>1</b></p></div></div></div><div class="accordion-item"><div class="accordion-header" id="headingfaq2"><h3 class="mb-0"><button type="button" class="btn btn-link" data-toggle="collapse" data-target="#faq2" aria-expanded="false" aria-controls="faq2">
              Q2
            </button></h3></div><div id="faq2" class="collapse" aria-labelledby="headingfaq2" data-parent="#faq"><div class="accordion-body">A2</div></div></div></div>',
      ],
      'faq, spaces between the tags of an answer' => [
        'vactory_faq/templates/accordion.html.twig',
        ['id' => 'f', 'items' => [['question' => 'Q', 'answer' => "<p>a</p>\n<p><b>x</b> <i>y</i></p>"]]],
        "\n" . '<div class="accordion accordion--faq" id="f"><div class="accordion-item"><div class="accordion-header" id="headingf1"><h3 class="mb-0"><button type="button" class="btn btn-link" data-toggle="collapse" data-target="#f1" aria-expanded="false" aria-controls="f1">
              Q
            </button></h3></div><div id="f1" class="collapse" aria-labelledby="headingf1" data-parent="#f"><div class="accordion-body"><p>a</p>
<p><b>x</b> <i>y</i></p></div></div></div></div>',
      ],
      'locator' => [
        'vactory_locator/templates/locator-entity-content-add-list.html.twig',
        ['types' => [['link' => '<a href="/a">A</a>'], ['link' => '<a href="/b">B</a>']]],
        '<dl><dt><a href="/a">A</a></dt><dt><a href="/b">B</a></dt></dl>',
      ],
      'social network, flag, likes' => [
        'vactory_social_network/templates/flag-content.html.twig',
        ['action' => 'flag', 'flag' => $flag, 'flaggable' => $node, 'attributes' => new Attribute(), 'likes_count' => 2],
        '<div class="flag-content flag-favorite js-flag-favorite-7 action-flag d-flex align-items-center"><div class=\'wrapper-icone\'><a rel="nofollow" class="favorite-icone d-flex justify-content-center align-items-center w-100"></a></div><div class=\'font-14 ml-2\'>2 likes</div></div>',
      ],
      'social network, unflag, no like' => [
        'vactory_social_network/templates/flag-content.html.twig',
        [
          'action' => 'unflag',
          'flag' => $flag,
          'flaggable' => $node,
          'attributes' => new Attribute(),
          'likes_count' => 0,
        ],
        '<div class="flag-content flag-favorite js-flag-favorite-7 action-unflag d-flex align-items-center"><div class=\'wrapper-icone\'><a rel="nofollow" class="favorite-icone active d-flex justify-content-center align-items-center w-100"></a></div></div>',
      ],
    ];
  }

}
