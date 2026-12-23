import { execFileSync } from 'node:child_process';
import { test, expect } from '@playwright/test';

/**
 * Cacheabilité d'un modèle du champ dynamique traité sans second argument
 * (Redmine #73032).
 *
 * Les hooks des projets (menus, blocs internes) appellent
 * vactory_decoupled.dynamic_field_manager::process() sans second argument :
 * la cacheabilité réunie pendant le traitement était perdue (NULL). Le parcours
 * traite, sur le site, la valeur d'un modèle actif, sans second argument :
 * une cacheabilité est renvoyée, avec le contexte de la requête. Les tags
 * réunis (listes, hook) sont vérifiés par le test Unit
 * DynamicFieldManagerCacheabilityTest.
 */

function drush(args: string[]): string {
  const [bin, ...pre] = (process.env.E2E_DRUSH as string).split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

// Valeur d'un modèle actif du profil (vactory_default, activé par run.sh),
// traitée sans second argument ; renvoie la cacheabilité obtenue.
const PROCESS = `
$widgets = \\Drupal::service('vactory_dynamic_field.vactory_provider_manager')->getWidgetsList();
$id = array_key_first($widgets['vactory_default'] ?? []);
$data = ['widget_id' => $id, 'widget_data' => json_encode(['0' => ['_weight' => 1]])];
$result = $id ? \\Drupal::service('vactory_decoupled.dynamic_field_manager')->process($data) : ['cacheability' => 'no template'];
$c = $result['cacheability'];
echo json_encode(is_object($c) ? ['class' => get_class($c), 'contexts' => $c->getCacheContexts(), 'template' => $id, 'data' => $result['data']['widget_data']] : ['class' => $c]);
`;

test('process() sans second argument : cacheabilité du modèle gardée', () => {
  test.skip(!process.env.E2E_DRUSH, 'E2E_DRUSH absent (lancer par run.sh)');
  const out = JSON.parse(drush(['php:eval', PROCESS]));
  test.skip(out.class === 'no template', 'vactory_default inactif');

  expect(out.class, `cacheabilité renvoyée (${out.template})`).toBe('Drupal\\Core\\Cache\\CacheableMetadata');
  expect(out.contexts).toContain('url.query_args:q');
  expect(JSON.parse(out.data).template, 'valeur traitée').toBe(out.template);
});
