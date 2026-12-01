#!/bin/sh
# Stellt den Webhook auf dem Server bereit. Als root ausführen.
set -e
SRC=/home/patrick/ringcx-interactions
DST=/var/www/ringcx-interactions
mkdir -p "$DST" /var/log/ringcx-webhook
cp -r "$SRC/lib" "$SRC/webhook" "$DST/"
cp "$SRC/config.php" "$DST/config.php"
chown -R root:www-data "$DST"
chmod -R u=rwX,g=rX,o= "$DST"
chmod 640 "$DST/config.php"
chown www-data:www-data /var/log/ringcx-webhook
chmod 750 /var/log/ringcx-webhook
cp "$SRC/deploy/rc-webhook.conf" /etc/apache2/sites-available/rc-webhook.conf
a2ensite rc-webhook >/dev/null
apache2ctl configtest
systemctl reload apache2
