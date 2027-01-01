import { test, expect } from '@playwright/test';
import { jsonapiUrl } from '../lib/router-client';

/**
 * Le client du front construit l'URL JSON:API depuis jsonapi.path.
 *
 * La réponse de /api/router donne le chemin relatif jsonapi.path à côté de
 * l'URL absolue jsonapi.individual (dépréciée). Le front préfixe jsonapi.path
 * par son DRUPAL_BASE_URL et n'utilise pas jsonapi.individual, même quand
 * celui-ci pointe vers un autre hôte ou est absent (Redmine #73584).
 */
test.describe('client du front : URL JSON:API depuis jsonapi.path', () => {
  const baseUrl = 'https://back.example.com';
  const path = '/en/api/node/vactory_page/0eee7c4a-a6e5-4f02-b07b-4100a3e5405f';

  test('préfixe jsonapi.path par DRUPAL_BASE_URL et ignore jsonapi.individual', () => {
    const router = {
      jsonapi: {
        individual: 'http://internal.example.org/en/api/node/vactory_page/0eee7c4a-a6e5-4f02-b07b-4100a3e5405f',
        path,
        resourceName: 'node--vactory_page',
      },
    };
    const params = new URLSearchParams({ include: 'field_vactory_paragraphs' });
    expect(jsonapiUrl(router, baseUrl, params)).toBe(`${baseUrl}${path}?include=field_vactory_paragraphs`);
  });

  test('fonctionne sans jsonapi.individual', () => {
    const router = { jsonapi: { path, resourceName: 'node--vactory_page' } };
    expect(jsonapiUrl(router, baseUrl)).toBe(`${baseUrl}${path}`);
  });

  test('garde la query de jsonapi.path (page d\'erreur)', () => {
    const router = { jsonapi: { path: `${path}?routerStatus=404` } };
    const params = new URLSearchParams({ include: 'field_vactory_paragraphs' });
    expect(jsonapiUrl(router, baseUrl, params)).toBe(`${baseUrl}${path}?routerStatus=404&include=field_vactory_paragraphs`);
  });

  test('refuse un jsonapi.path absent ou absolu', () => {
    expect(() => jsonapiUrl({ jsonapi: {} }, baseUrl)).toThrow(/jsonapi\.path/);
    expect(() => jsonapiUrl({ jsonapi: { path: 'https://internal.example.org/en/api/node/vactory_page/x' } }, baseUrl)).toThrow(/jsonapi\.path/);
  });
});
