#!/bin/bash

cd /var/app

# Starting Investbrain
echo "CuKWhOKWliAgICAgICAg4paXIOKWjCAgICAg4paYICAK4paQIOKWm+KWjOKWjOKWjOKWiOKWjOKWm+KWmOKWnOKWmOKWm+KWjOKWm+KWmOKWgOKWjOKWjOKWm+KWjArilp/ilpbilozilozilprilpjilpnilpbiloTilozilpDilpbilpnilozilowg4paI4paM4paM4paM4paMCg==" | base64 -d
printf "%15s$VERSION\n"

echo -e "\n====================== Validating environment...  ====================== "

# Ensure app storage directory is scaffolded
mkdir -p storage/framework/cache \
          storage/framework/sessions \
          storage/framework/views \
          storage/app \
          storage/logs

timestamp=$(date -u "+[%Y-%m-%d %H:%M:%S]")
echo "$timestamp Investbrain starting ($VERSION)..." >> storage/logs/laravel.log

echo -e "\n > Storage directory scaffolding is OK... "

# Ensure storage directory is permissioned for www-data
chmod -R 775 storage
chown -R www-data:www-data storage

echo -e "\n > Permissions are OK... "

# Ensure app key exists / generate if required
KEY_FILE="storage/app/.key"
if [ -z "$APP_KEY" ] && [ ! -s "$KEY_FILE" ]; then

    draw_box() {
      local text="$1"
      local length=${#text}
      local border=$(printf '%*s' "$((length + 4))" | tr ' ' '*')

      echo -e "\n\n$border"
      echo "* $text *"
      echo "$border"
    }

    export APP_KEY="$(php artisan key:generate --show)"

    echo -e "\n > Oops! The required APP_KEY configuration is missing! Generated app key and saved in $KEY_FILE"

    echo "$APP_KEY" > "$KEY_FILE"

    draw_box $APP_KEY
else
    echo -e "\n > APP_KEY is OK... "
fi

# Ensure Passport signing keys exist / generate if required
if [ -z "$PASSPORT_PRIVATE_KEY" ] && [ ! -s "storage/oauth-private.key" ]; then
    echo $(php artisan passport:keys --no-interaction)

    echo -e "\n > Generated Passport keys and saved in storage/ "
else
    echo -e "\n > Passport keys are OK... "
fi

# Passport refuses a private key others can read, and the chmod above loosens the keys on every start
if [ -f "storage/oauth-private.key" ]; then
    chown www-data:www-data storage/oauth-*.key
    chmod 600 storage/oauth-*.key
fi

# Enable browser impersonation (curl-impersonate, on by default) by putting the bundled libcurl
# ahead of the system one on the dynamic linker's search path for every process, `docker exec` included
LD_PATH_FILE="/etc/ld-musl-$(uname -m).path"
if [ -n "$CURL_IMPERSONATE" ] && [ "$CURL_IMPERSONATE" != "false" ]; then
    printf '%s\n' /usr/local/lib/curl-impersonate /lib /usr/local/lib /usr/lib > "$LD_PATH_FILE"

    # An unknown browser makes every curl_init() fail, which would break all outbound requests
    php -r 'exit(! str_contains(curl_version()["version"], "IMPERSONATE") ? 1 : (curl_init() === false ? 2 : 0));' 2>/dev/null
    status=$?

    if [ $status -eq 0 ]; then
        echo -e "\n > Browser impersonation is OK ($CURL_IMPERSONATE)... "
    else
        if [ $status -eq 2 ]; then
            echo -e "\n > Oops! CURL_IMPERSONATE=$CURL_IMPERSONATE is not a supported browser. Browser impersonation is disabled... "
        else
            echo -e "\n > Oops! Could not load curl-impersonate. Browser impersonation is disabled... "
        fi

        rm -f "$LD_PATH_FILE"
        unset CURL_IMPERSONATE
    fi
else
    # The Yahoo library drops its User-Agent whenever CURL_IMPERSONATE is set, even to "false"
    rm -f "$LD_PATH_FILE"
    unset CURL_IMPERSONATE
    echo -e "\n > Browser impersonation is off... "
fi

echo -e "\n====================== Running migrations...  ====================== "

# Wait 60 seconds for database to be ready
RETRIES=12 
DELAY=5
run_migrations() {
    sleep $DELAY
    output=$(php artisan migrate --force 2>/dev/null)
    if [[ $? -eq 0 ]]; then
        echo "$output"
        return 0
    else
        return 1
    fi
}
until run_migrations; do
  RETRIES=$((RETRIES-1))
  if [[ $RETRIES -le 0 ]]; then
    echo -e "\n > Database is not ready after one minute. Exiting... \n"
    exit 1
  fi
  echo -e "\n > Waiting for database to be ready... retrying in $DELAY seconds. \n"
done

echo -e "\n====================== Cleaning up...  ====================== \n"

# Clear caches
echo $(php artisan cache:clear)
echo $(php artisan view:clear)
echo $(php artisan route:clear)
echo $(php artisan event:clear)

# Re-create caches
echo $(php artisan route:cache)
echo $(php artisan event:cache)

# Load market data for the welcome tour's sample portfolio in the background, so startup doesn't wait on it
su -s /bin/sh www-data -c "php artisan refresh:sample-data" > /dev/null 2>&1 &

echo -e "\n====================== Spinning up Supervisor daemon...  ====================== \n"

exec supervisord -c /etc/supervisor/conf.d/supervisord.conf
