#!/bin/sh
# Nightly from cron (as postgres). Point DEST at a second disk, then copy it off-site too.
set -e
DEST=${DEST:-/mnt/backup}
pg_dump -Fc cybercafe > "$DEST/cybercafe-$(date +%F).dump"
find "$DEST" -name 'cybercafe-*.dump' -mtime +30 -delete
