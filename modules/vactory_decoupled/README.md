# Vactory decoupled
Enhance jsonapi module to our needs using many custom submodules.

### Installation
`drush en vactory_decoupled -y`

### Dependencies
- decoupled_router
- jsonapi
- jsonapi_extras
- jsonapi_defaults
- jsonapi_user_resources
- simple_oauth
- vactory_api_key_auth
- media
- vactory_page
- vactory_paragraphs
- social_auth
- features
- vactory_decoupled_breadcrumb
- vactory_decoupled_theme_switcher
- user_registrationpassword
- ultimate_cron

### Settings form
The module settings form is accessible via:
`/admin/config/system/decoupled-settings`

#### Secure routes (reCAPTCHA)
POST requests on the listed routes need a valid reCAPTCHA token
(`g-recaptcha-response`, at the top level of the JSON body or as a request
parameter); otherwise Drupal answers 403, with the JSON:API error pointer
`/data/attributes/captcha`. One line per route, as a path or a route name:
- a path matches without its language prefix, whatever its case and trailing
  slash: `/api/user/password/reset` (or `/fr/api/user/password/reset`)
  protects the route in every language;
- a line without leading slash is a route name, for example
  `jsonapi_user_resources.password_reset`.

### Password reset and registration limits
`POST /{prefix}/user/password/reset` and `POST /{prefix}/user/register`
(jsonapi_user_resources) are limited per targeted account (e-mail, or name
for a reset by name): 5 requests per hour by default, counted whether the
account exists or not. Over the limit, Drupal answers 429 (JSON:API error,
`Retry-After` header in seconds) and logs a warning in the
`vactory_decoupled` channel, without the e-mail. The password reset answers
202 with the same body whether the account exists or not.

A limit per client IP address is off by default: a decoupled front that calls
Drupal from its server would share one address for all its visitors. When
turned on, it only counts an address given by a configured reverse proxy
(`reverse_proxy` setting), never the direct peer, a proxy, or a server listed
in `server_addresses`. Settings, in `settings.php` (a limit of 0 turns the
count off):
```php
$settings['vactory_decoupled_user_flood'] = [
  'password_reset' => [
    'limit' => 5,
    'window' => 3600,
    'ip_limit' => 0,
    'ip_window' => 3600,
  ],
  'registration' => [
    'limit' => 5,
    'window' => 3600,
    'ip_limit' => 0,
    'ip_window' => 3600,
  ],
  'server_addresses' => [],
];
```
