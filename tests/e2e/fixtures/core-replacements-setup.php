<?php

/**
 * @file
 * Content of the parcours core-replacements.spec.ts (Redmine #72292).
 *
 * Run by `drush php:script`. Creates, under a run id:
 * - a Dynamic Field template (volatile) whose Twig embeds two views with
 *   vactory_render('views', ...), on a published page;
 * - a long text field shown with the "Excerpt" formatter of vactory_field on
 *   pages, filled on that page;
 * - a content block placed in the default theme (read by the front in
 *   internal_blocks);
 * - an OAuth client and an account, with the one-time link the password
 *   reset mail of the decoupled site gives (token callback of
 *   vactory_decoupled); /oauth/one-time-token off the captcha routes.
 *
 * Prints one JSON object, read by the spec in memory. It holds the client
 * secret and the link of a throw-away account of the local instance: the
 * spec never prints it. core-replacements-cleanup.php removes it all.
 */

use Drupal\block\Entity\Block;
use Drupal\block_content\Entity\BlockContent;
use Drupal\consumers\Entity\Consumer;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Serialization\Yaml;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\user\Entity\User;

$run = 'e2e' . substr(bin2hex(random_bytes(4)), 0, 6);
\Drupal::service('module_installer')->install(['vactory_dynamic_field_volatile']);

// Dynamic Field template embedding views.
$df_dir = \Drupal::service('file_system')->realpath('private://') . '/volatile-df/' . $run;
mkdir($df_dir, 0777, TRUE);
file_put_contents($df_dir . '/settings.yml', Yaml::encode([
  'name' => 'E2E render view',
  'multiple' => FALSE,
  'category' => 'Test',
  'enabled' => TRUE,
  'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
]));
file_put_contents($df_dir . '/template.html.twig',
  "<div class=\"e2e-view-recent\">{{ vactory_render('views', 'content_recent', 'block_1') }}</div>\n"
  . "<div class=\"e2e-view-content\">{{ vactory_render('views', 'content', 'page_1') }}</div>\n");

// Excerpt field on pages.
$field_name = 'field_' . $run;
$storage = FieldStorageConfig::create([
  'field_name' => $field_name,
  'entity_type' => 'node',
  'type' => 'text_long',
]);
$storage->save();
FieldConfig::create(['field_storage' => $storage, 'bundle' => 'vactory_page', 'label' => 'E2E excerpt'])->save();
EntityViewDisplay::load('node.vactory_page.default')->setComponent($field_name, [
  'type' => 'vactory_field_excerpt_formatter',
  'label' => 'hidden',
  'weight' => 100,
  'settings' => ['trim_length' => '60'],
])->save();

$listed = Node::create([
  'type' => 'vactory_page',
  'title' => 'Listed ' . $run,
  'status' => 1,
  'moderation_state' => 'published',
]);
$listed->save();
$paragraph = Paragraph::create([
  'type' => 'vactory_component',
  'field_vactory_component' => [
    'widget_id' => 'vactory_dynamic_field_volatile:' . $run,
    'widget_data' => json_encode([['title' => 'E2E']]),
  ],
]);
$paragraph->save();
$page = Node::create([
  'type' => 'vactory_page',
  'title' => 'Page ' . $run,
  'status' => 1,
  'moderation_state' => 'published',
  'field_vactory_paragraphs' => [
    ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()],
  ],
  $field_name => [
    'value' => '<p>First sentence of the excerpt. Second sentence is longer than the first one.</p>',
    'format' => 'basic_html',
  ],
]);
$page->save();

// Content block in the first region of the default theme.
$theme = \Drupal::config('system.theme')->get('default');
$regions = array_keys(\Drupal::service('theme_handler')->getTheme($theme)->info['regions']);
$block_content = BlockContent::create(['type' => 'vactory_block_component', 'info' => 'Block ' . $run]);
$block_content->save();
Block::create([
  'id' => $run . '_block',
  'theme' => $theme,
  'region' => reset($regions),
  'plugin' => 'block_content:' . $block_content->uuid(),
  'weight' => 0,
  'settings' => ['label' => 'Block ' . $run, 'label_display' => '0'],
])->save();

// OAuth client and account with the link of the password reset mail. The
// token route is taken off the captcha-protected routes for the run (the
// front sends a captcha answer), restored by the cleanup.
$settings = \Drupal::configFactory()->getEditable('vactory_decoupled.settings');
$routes = (string) $settings->get('routes');
\Drupal::state()->set('e2e_core_replacements.routes.' . $run, $routes);
$kept = array_filter(explode("\n", $routes), fn($route) => !str_ends_with(trim($route), '/oauth/one-time-token'));
$settings->set('routes', implode("\n", $kept))->save();
$client_id = $run . '_client';
$secret = bin2hex(random_bytes(16));
$consumer = Consumer::create([
  'label' => 'E2E ' . $run,
  'client_id' => $client_id,
  'secret' => $secret,
  'confidential' => TRUE,
  'roles' => [],
]);
if ($consumer->hasField('grant_types')) {
  $consumer->set('grant_types', ['password', 'refresh_token']);
}
$consumer->save();
$account = User::create([
  'name' => $run . '_user',
  'mail' => $run . '_user@example.com',
  'status' => 1,
  'pass' => bin2hex(random_bytes(16)),
]);
$account->save();
$text = \Drupal::token()->replace('[user:one-time-login-url]', ['user' => $account], [
  'callback' => '_vactory_decoupled_user_mail_tokens',
  'clear' => TRUE,
]);
parse_str((string) parse_url($text, PHP_URL_QUERY), $link);

print json_encode([
  'run' => $run,
  'page' => ['nid' => (int) $page->id(), 'uuid' => $page->uuid(), 'path' => $page->toUrl()->toString()],
  'listed' => $listed->label(),
  'block' => $run . '_block',
  'client' => ['id' => $client_id, 'secret' => $secret],
  'link' => [
    'uid' => (string) $link['uid'],
    'timestamp' => (string) $link['timestamp'],
    'hash' => (string) $link['hash'],
  ],
]);
