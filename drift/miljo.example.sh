# Per-server settings for the scripts in drift/. Copy to drift/miljo.local.sh
# on the server (that file is gitignored, so deploys never touch it). Every
# value is optional; the defaults below match the original production server.
#
# Sourced from the site root by deploy.sh, post-deploy.sh and lib-server.sh.

# Public address that post-deploy.sh health-checks after a deploy.
# SITE_URL="https://gob.betelkyrkan.se"

# Where deploy.sh saves files it replaces. Must be writable by the deploy user.
# BACKUP_ROOT="$HOME/deploy-backup"

# Command named in error messages and in server commit bodies. Only text; set
# it to how you start the server update script on this server (for instance
# the name of a symlink in ~/bin).
# UPDATE_COMMAND="drift/drupal-uppdatera.sh"

# Used by drupal-uppdatera.sh only. WEBROT is the directory that holds the
# site directories; the default is the parent of the project root that the
# script lives in. DUMPKATALOG is where the database dumps are written.
# WEBROT="/var/www"
# DUMPKATALOG="$HOME/drupal-dumpar"
