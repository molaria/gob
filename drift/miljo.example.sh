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
# it to wherever the server update script lives on this server.
# UPDATE_COMMAND="~/bin/drupal-uppdatera.sh"
