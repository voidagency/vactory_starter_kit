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
  `jsonapi_user_resources.password_reset`; the form refuses an unknown one.

### Password reset and registration limits
`POST /{prefix}/user/password/reset` and `POST /{prefix}/user/register`
(jsonapi_user_resources) are limited per targeted account (e-mail, or name
for a reset by name): 5 requests per hour by default, counted whether the
account exists or not. Over the limit, Drupal answers 429 (JSON:API error,
`Retry-After` header: the whole window in seconds, an upper bound) and logs
a warning in the `vactory_decoupled` channel, without the e-mail. A `name`
or `mail` that is not a non-empty string is refused (422). The password reset
answers 202 with the same body whether the account exists or not; it also
counts the account found by its id, with the counter and the limit of core's
password form (`user.password_request_user`, `user.flood`: `user_limit` per
`user_window`): over that limit, the answer is the same and no mail is sent.
Registration creates a new account per address: its limit only covers
repeated requests for the same address, the reCAPTCHA covers the rest.

A limit per client IP address is off by default: a decoupled front that calls
Drupal from its server would share one address for all its visitors. When
turned on, it only counts an address given by a configured reverse proxy
(`reverse_proxy` setting), never the direct peer, a proxy, or a server listed
in `server_addresses` (addresses or CIDR ranges). Settings, in `settings.php` (a limit of 0 turns the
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

### Password update by one-time login code
`PATCH /{prefix}/user/{user}/password/update` (jsonapi_user_resources)
changes a password without a session, from a one-time login code. It is
closed by default (403 for everyone). A site whose front uses it (the
"forgotten password" widget of the Next fronts) reopens it in settings.php,
then rebuilds the router (`drush cr`):
```php
$settings['vactory_decoupled_allow_password_update'] = TRUE;
```
Only the boolean `TRUE` reopens it. Reopened or not, an account that has no
password (created by an identity provider, or imported) is refused there and
by the one-time login routes (`/oauth/one-time-token`,
`/oauth/one-time-token-check`), with the answer given to a code that is not
valid, and a warning in the `vactory_decoupled` channel. The request of the
reset e-mail (`POST /{prefix}/user/password/reset`) stays open.
