#!/usr/bin/env python3
"""Keycloak partagé des instances stack (Redmine #71573).

Appelé par scripts/stack/stack ; ne s'utilise pas seul. Parle à l'API
d'administration du Keycloak local (conteneur vsk-keycloak) par son adresse
publique (http://localhost:<port>). Aucun secret n'est affiché : mots de
passe, secret du client et jetons vont dans des fichiers en 600.

Sous-commandes :
  wait <url> <realm> <secondes>
  register <url> <admin.env> <realm> <instance> <secrets.env> <site> <interne>
  unregister <url> <admin.env> <realm> <instance>
  instances <url> <admin.env> <realm>
  token <url> <realm> <secrets.env> <verified|unverified> <fichier>

Par instance <nom> : client confidentiel « vsk-<nom> » (connexion du site,
adresses de retour du site), client public « vsk-<nom>.api » (jeton par mot
de passe, tests de l'API ; le point, interdit dans un nom d'instance, évite
qu'une instance « a-api » prenne le client de « a »), comptes « <nom>-verified » (e-mail vérifié) et
« <nom>-unverified ».
"""

import json
import os
import secrets
import sys
import time
import uuid
import urllib.error
import urllib.parse
import urllib.request

PREFIX = 'vsk-'
# Suffixe du client public : « . » n'est pas permis dans un nom d'instance.
API_SUFFIX = '.api'
USERS = {
    'verified': ('Jane', 'Verified', True, '+212600000001'),
    'unverified': ('Joe', 'Unverified', False, '+212600000002'),
}


class KeycloakError(Exception):
    """Erreur lisible, sans secret."""


def read_env(path):
    values = {}
    if os.path.isfile(path):
        with open(path, encoding='utf-8') as handle:
            for line in handle:
                line = line.rstrip('\n')
                if line and not line.startswith('#') and '=' in line:
                    key, value = line.split('=', 1)
                    values[key.strip()] = value
    return values


def write_env(path, values, title):
    """Réécrit un fichier clé=valeur en 600, sur place.

    Sur place et non par renommage : le fichier est monté seul dans le
    conteneur web, qui garderait l'ancien fichier après un renommage.
    """
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, 'w', encoding='utf-8') as handle:
        handle.write('# %s Ne pas afficher ni partager.\n' % title)
        for key, value in values.items():
            if not key.startswith('#'):
                handle.write('%s=%s\n' % (key, value))
    os.chmod(path, 0o600)


def instance_values(name, site, public, internal, realm, current):
    """Valeurs Keycloak de l'instance : secrets gardés, adresses refaites."""
    values = dict(current)
    fixed = {
        'STACK_KC_PUBLIC_URL': public,
        'STACK_KC_INTERNAL_URL': internal,
        'STACK_KC_REALM': realm,
        'STACK_KC_SITE_URL': site,
        'STACK_KC_CLIENT_ID': PREFIX + name,
        'STACK_KC_API_CLIENT_ID': PREFIX + name + API_SUFFIX,
        'STACK_KC_USER_VERIFIED': name + '-verified',
        'STACK_KC_USER_UNVERIFIED': name + '-unverified',
    }
    values.update(fixed)
    # Générés une fois : un nouveau « up » garde les mêmes.
    for key, size in (('STACK_KC_CLIENT_SECRET', 32),
                      ('STACK_KC_USER_VERIFIED_PASSWORD', 18),
                      ('STACK_KC_USER_UNVERIFIED_PASSWORD', 18)):
        if not values.get(key):
            values[key] = secrets.token_urlsafe(size)
    return values


def redirect_uris(site):
    """Adresses de retour : le site (navigateur) et http://localhost (tests).

    Le joker couvre /mo_callback et /mo_login (vactory_sso, avec ou sans
    préfixe de langue) et le retour de vactory_keycloak. http://localhost
    est l'adresse du site vue de son propre conteneur (tests ExistingSite).
    """
    return [site.rstrip('/') + '/*', 'http://localhost/*']


def confidential_client(name, site, secret):
    return {
        'clientId': PREFIX + name,
        'name': 'Instance stack %s (site)' % name,
        'enabled': True,
        'protocol': 'openid-connect',
        'publicClient': False,
        'clientAuthenticatorType': 'client-secret',
        'secret': secret,
        'standardFlowEnabled': True,
        'directAccessGrantsEnabled': False,
        'implicitFlowEnabled': False,
        'serviceAccountsEnabled': False,
        'redirectUris': redirect_uris(site),
        'webOrigins': [site.rstrip('/')],
        'attributes': {'post.logout.redirect.uris': site.rstrip('/') + '/*'},
        'protocolMappers': [
            phone_mapper('phone attribute', 'phone', False),
            phone_mapper('phone attribute (nested)', 'attributes.phone', True),
        ],
    }


def phone_mapper(label, claim, nested):
    return {
        'name': label,
        'protocol': 'openid-connect',
        'protocolMapper': 'oidc-usermodel-attribute-mapper',
        'consentRequired': False,
        'config': {
            'user.attribute': 'phone',
            'claim.name': claim,
            'jsonType.label': 'String',
            'multivalued': 'true' if nested else 'false',
            'id.token.claim': 'false' if nested else 'true',
            'access.token.claim': 'false' if nested else 'true',
            'userinfo.token.claim': 'true',
            'introspection.token.claim': 'false' if nested else 'true',
        },
    }


def api_client(name):
    return {
        'clientId': PREFIX + name + API_SUFFIX,
        'name': 'Instance stack %s (jetons des tests)' % name,
        'enabled': True,
        'protocol': 'openid-connect',
        'publicClient': True,
        'standardFlowEnabled': False,
        'directAccessGrantsEnabled': True,
    }


def user_id(username):
    """Identifiant fixe du compte (claim « sub »), le même après un realm neuf.

    Le site garde l'identifiant Keycloak d'un compte déjà relié et refuse
    ensuite un autre identifiant pour ce compte (vactory_decoupled) : un
    identifiant tiré au hasard à chaque realm neuf bloquerait les comptes de
    test déjà connectés une fois.
    """
    return str(uuid.uuid5(uuid.NAMESPACE_URL, 'vactory-stack-keycloak:' + username))


def user_body(name, kind, password):
    first, last, verified, phone = USERS[kind]
    username = '%s-%s' % (name, kind)
    return {
        'id': user_id(username),
        'username': username,
        'enabled': True,
        'email': '%s.%s@example.com' % (name, kind),
        'emailVerified': verified,
        'firstName': first,
        'lastName': last,
        'attributes': {'phone': [phone]},
        'requiredActions': [],
        'credentials': [{'type': 'password', 'value': password, 'temporary': False}],
    }


class Admin:
    """Client minimal de l'API d'administration (jeton du compte admin)."""

    def __init__(self, url, admin_env, realm):
        self.url = url.rstrip('/')
        self.realm = realm
        env = read_env(admin_env)
        try:
            form = {
                'grant_type': 'password',
                'client_id': 'admin-cli',
                'username': env['KC_BOOTSTRAP_ADMIN_USERNAME'],
                'password': env['KC_BOOTSTRAP_ADMIN_PASSWORD'],
            }
        except KeyError as exc:
            raise KeycloakError('compte admin absent de %s' % admin_env) from exc
        data = post_form(self.url + '/realms/master/protocol/openid-connect/token', form)
        self.token = data['access_token']

    def call(self, method, path, body=None):
        req = urllib.request.Request(
            self.url + '/admin/realms/' + self.realm + path,
            method=method,
            data=json.dumps(body).encode() if body is not None else None,
            headers={'Authorization': 'Bearer ' + self.token, 'Content-Type': 'application/json'},
        )
        try:
            with urllib.request.urlopen(req, timeout=30) as response:
                raw = response.read()
        except urllib.error.HTTPError as exc:
            raise KeycloakError('%s %s : HTTP %s' % (method, path.split('?')[0], exc.code)) from None
        return json.loads(raw) if raw else None

    def client(self, client_id):
        found = self.call('GET', '/clients?clientId=' + urllib.parse.quote(client_id))
        return found[0] if found else None

    def user(self, username):
        found = self.call('GET', '/users?exact=true&username=' + urllib.parse.quote(username))
        return found[0] if found else None

    def upsert_client(self, body):
        current = self.client(body['clientId'])
        if current:
            # Mappers : ajoutés à la création seulement (un PUT ne les touche pas).
            body = {k: v for k, v in body.items() if k != 'protocolMappers'}
            self.call('PUT', '/clients/' + current['id'], dict(current, **body))
        else:
            self.call('POST', '/clients', body)

    def upsert_user(self, body):
        current = self.user(body['username'])
        if current and current['id'] != body['id']:
            # Compte créé avant les identifiants fixes : recréé.
            self.call('DELETE', '/users/' + current['id'])
            current = None
        if current:
            credentials = body['credentials']
            rest = {k: v for k, v in body.items() if k != 'credentials'}
            self.call('PUT', '/users/' + current['id'], dict(current, **rest))
            self.call('PUT', '/users/' + current['id'] + '/reset-password', credentials[0])
        else:
            # Import partiel : seul chemin de l'API qui garde l'identifiant donné.
            self.call('POST', '/partialImport', {'ifResourceExists': 'FAIL', 'users': [body]})

    def delete_client(self, client_id):
        current = self.client(client_id)
        if current:
            self.call('DELETE', '/clients/' + current['id'])
            return 1
        return 0

    def delete_user(self, username):
        current = self.user(username)
        if current:
            self.call('DELETE', '/users/' + current['id'])
            return 1
        return 0


def post_form(url, form):
    data = urllib.parse.urlencode(form).encode()
    try:
        with urllib.request.urlopen(url, data, timeout=30) as response:
            return json.load(response)
    except urllib.error.HTTPError as exc:
        # Le corps peut citer le compte, jamais le mot de passe : seul le code est rendu.
        raise KeycloakError('%s : HTTP %s' % (url.split('?')[0], exc.code)) from None
    except urllib.error.URLError as exc:
        raise KeycloakError('%s injoignable (%s)' % (url.split('/realms/')[0], exc.reason)) from None


def cmd_wait(url, realm, seconds):
    deadline = time.time() + int(seconds)
    probe = url.rstrip('/') + '/realms/' + realm + '/.well-known/openid-configuration'
    while time.time() < deadline:
        try:
            with urllib.request.urlopen(probe, timeout=5) as response:
                if response.status == 200:
                    return 0
        except (urllib.error.URLError, OSError):
            pass
        time.sleep(2)
    raise KeycloakError('Keycloak sans réponse après %s s (%s)' % (seconds, probe))


def cmd_register(url, admin_env, realm, name, secrets_env, site, internal):
    values = instance_values(name, site, url.rstrip('/'), internal.rstrip('/'), realm, read_env(secrets_env))
    title = "Secrets de l'instance stack « %s »." % name
    write_env(secrets_env, values, title)
    admin = Admin(url, admin_env, realm)
    admin.upsert_client(confidential_client(name, site, values['STACK_KC_CLIENT_SECRET']))
    admin.upsert_client(api_client(name))
    for kind in USERS:
        admin.upsert_user(user_body(name, kind, values['STACK_KC_USER_%s_PASSWORD' % kind.upper()]))
    print('clients %s, %s ; comptes %s, %s' % (
        values['STACK_KC_CLIENT_ID'], values['STACK_KC_API_CLIENT_ID'],
        values['STACK_KC_USER_VERIFIED'], values['STACK_KC_USER_UNVERIFIED']))
    return 0


def cmd_unregister(url, admin_env, realm, name):
    admin = Admin(url, admin_env, realm)
    clients = admin.delete_client(PREFIX + name) + admin.delete_client(PREFIX + name + API_SUFFIX)
    users = sum(admin.delete_user('%s-%s' % (name, kind)) for kind in USERS)
    print('%d client(s) et %d compte(s) retirés' % (clients, users))
    return 0


def cmd_instances(url, admin_env, realm):
    admin = Admin(url, admin_env, realm)
    for client in admin.call('GET', '/clients?max=1000'):
        cid = client.get('clientId', '')
        if cid.startswith(PREFIX) and not cid.endswith(API_SUFFIX) and not client.get('publicClient'):
            print(cid[len(PREFIX):])
    return 0


def cmd_token(url, realm, secrets_env, kind, out):
    if kind not in USERS:
        raise KeycloakError('compte « %s » inconnu : verified ou unverified' % kind)
    env = read_env(secrets_env)
    if not env.get('STACK_KC_API_CLIENT_ID'):
        raise KeycloakError("instance sans Keycloak : « stack up <nom> --keycloak »")
    data = post_form(url.rstrip('/') + '/realms/' + realm + '/protocol/openid-connect/token', {
        'grant_type': 'password',
        'client_id': env['STACK_KC_API_CLIENT_ID'],
        'username': env['STACK_KC_USER_%s' % kind.upper()],
        'password': env['STACK_KC_USER_%s_PASSWORD' % kind.upper()],
        'scope': 'openid email profile',
    })
    os.makedirs(os.path.dirname(out), mode=0o700, exist_ok=True)
    fd = os.open(out, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, 'w') as handle:
        handle.write(data['access_token'])
    os.chmod(out, 0o600)
    print('jeton de %s (valable %s s) écrit dans %s' % (env['STACK_KC_USER_%s' % kind.upper()], data.get('expires_in', '?'), out))
    return 0


COMMANDS = {
    'wait': (cmd_wait, 3),
    'register': (cmd_register, 7),
    'unregister': (cmd_unregister, 4),
    'instances': (cmd_instances, 3),
    'token': (cmd_token, 5),
}


def main(argv):
    if len(argv) < 2 or argv[1] not in COMMANDS or len(argv) - 2 != COMMANDS[argv[1]][1]:
        sys.stderr.write(__doc__)
        return 2
    func = COMMANDS[argv[1]][0]
    try:
        return func(*argv[2:])
    except KeycloakError as exc:
        sys.stderr.write('keycloak : %s\n' % exc)
        return 1


if __name__ == '__main__':
    sys.exit(main(sys.argv))
