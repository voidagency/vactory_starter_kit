# Run "composer install" after a merge, only when it is safe and useful
# (Redmine #72700).
# Skipped:
# - in a secondary worktree (git-dir differs from the common git-dir): its
#   vendor/ is often a link to the main checkout's vendor, which composer
#   would rewrite through the link;
# - when vendor/ is a symbolic link, for the same reason;
# - when composer.lock did not change in the merge.
if [ "$(git rev-parse --git-dir)" != "$(git rev-parse --git-common-dir)" ]; then
  echo "post-merge: secondary worktree, composer install skipped."
  exit 0
fi
if [ -L vendor ]; then
  echo "post-merge: vendor/ is a symbolic link, composer install skipped."
  exit 0
fi
if git rev-parse -q --verify ORIG_HEAD >/dev/null && git diff --quiet ORIG_HEAD HEAD -- composer.lock; then
  echo "post-merge: composer.lock unchanged, composer install skipped."
  exit 0
fi
# Load ~/.bash_profile & ~/.profile for users which used an alias of composer command.
file="$HOME/.profile"
if [ -a "$file" ]; then
    source $file;
fi
file="$HOME/.bash_profile"
if [ -a "$file" ]; then
    source $file;
fi
composer install;
