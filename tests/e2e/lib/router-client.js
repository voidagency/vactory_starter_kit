/**
 * URL JSON:API construite par le front à partir de la réponse de /api/router.
 *
 * Le front lit le chemin relatif `jsonapi.path` et le préfixe par son
 * `DRUPAL_BASE_URL` ; il n'utilise pas `jsonapi.individual` (Redmine #73584).
 *
 * @param {{jsonapi?: {path?: string, individual?: string}}} router
 *   Réponse de /api/router.
 * @param {string} baseUrl
 *   DRUPAL_BASE_URL du front.
 * @param {URLSearchParams} [params]
 *   Paramètres JSON:API à ajouter.
 * @returns {string}
 *   URL JSON:API.
 */
function jsonapiUrl(router, baseUrl, params) {
  const path = router && router.jsonapi && router.jsonapi.path;
  if (typeof path !== 'string' || !path.startsWith('/')) {
    throw new Error('jsonapi.path du routeur manquant ou non relatif');
  }
  const query = params ? params.toString() : '';
  const suffix = query ? `${path.includes('?') ? '&' : '?'}${query}` : '';
  return `${baseUrl.replace(/\/$/, '')}${path}${suffix}`;
}

module.exports = { jsonapiUrl };
