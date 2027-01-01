red=`tput setaf 9`
green=`tput setaf 10`
yellow=`tput setaf 11`
cyan=`tput setaf 14`
gray=`tput setaf 7`
reset=`tput sgr0`
pink=`tput setaf 13`
# Get staged files that have modified|added|conflict status then filter by php extensions.
files=($(git diff --cached --name-status --diff-filter=ACM | grep -E "\.(php|module|install|profile|test|inc|theme)$" | sed -E "s/(A|M|C)[[:space:]]+//g"));
# No PHP file in the commit: nothing to check. Called without a file,
# lint/Blocks.php would check every block of the profile (Redmine #73249).
if [ ${#files[@]} -eq 0 ]; then
  return 0 2>/dev/null || exit 0
fi
# vendor/ of this tree, or of the main checkout when this tree has none: an
# instance tree of scripts/stack, whose vendor/ is an empty mount point, or a
# git worktree without vendor/ (Redmine #72411). Also read by the PHP scripts
# of the hook (VACTORY_HOOK_VENDOR).
vendor=vendor
if [ ! -x "$vendor/bin/phpcs" ]; then
  common=`git rev-parse --path-format=absolute --git-common-dir 2>/dev/null`
  if [ -n "$common" ] && [ -x "$common/../vendor/bin/phpcs" ]; then
    vendor=`cd "$common/.." && pwd`/vendor
  fi
fi
if [ ! -x "$vendor/bin/phpcs" ]; then
  echo "${red}pre-commit: no vendor/bin/phpcs here nor in the main checkout: run composer install in the main checkout.${reset}"
  return 1 2>/dev/null || exit 1
fi
export VACTORY_HOOK_VENDOR="$vendor"
# Set the PHPCS standards: Drupal (coder) and Slevomat, which the Drupal
# standard of coder 8.3.31 references (Redmine #72714).
output=`"$vendor/bin/phpcs" --config-set installed_paths "$vendor/drupal/coder/coder_sniffer,$vendor/slevomat/coding-standard"`;
# What blocks the commit and what only warns (Redmine #73035):
# - the "_FRONTEND context" rule (InterfaceTranslationStandard) only warns,
#   on code that answers the fronts; it never blocks;
# - phpcs with the Drupal standard blocks on errors and warnings, as the CI
#   does (same script, scripts/githooks/phpCodeSniffer.php);
# - the cache rule of blocks (lint/Blocks.php) blocks.
if [ ${#files[@]} -gt 0 ]; then
  echo ${yellow};
  "$vendor/squizlabs/php_codesniffer/bin/phpcs" --standard=scripts/githooks/lint/InterfaceTranslationStandard --extensions=module,php,inc -q ${files[*]};
  echo ${reset};
fi
# Validate Drupal coding standards, then the cache of blocks.
echo ${red};
php scripts/githooks/phpCodeSniffer.php ${files[*]} && (echo ${yellow};php scripts/githooks/lint/Blocks.php ${files[*]} && (echo ${reset}; exit 0) || (echo ${reset}; exit 1)) || (echo ${reset}; exit 1)
