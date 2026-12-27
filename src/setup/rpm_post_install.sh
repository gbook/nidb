#!/bin/bash

# look for and read an existing config file
new_installation=1
CONFIG_FILE=""
declare -A config
POSSIBLE_FILES=(
    "/nidb/nidb.cfg"
    "/nidb/bin/nidb.cfg"
    "/etc/nidb/nidb.cfg"
    "/usr/local/etc/nidb/nidb.cfg"
    "$HOME/.config/nidb/nidb.cfg"
    "./nidb.cfg"
    "/nidb/programs/nidb.cfg"
)

setup_dcmrcv_service() {
    echo 'Setting up dcmrcv...'

    if command -v systemctl >/dev/null 2>&1 && [[ -f /nidb/setup/dcmrcv.service ]]; then
        cp /nidb/setup/dcmrcv.service /etc/systemd/system/
        systemctl daemon-reload
        systemctl enable dcmrcv.service
        systemctl restart dcmrcv.service
        return
    fi

    if [[ -f /nidb/setup/dcmrcv ]]; then
        cp /nidb/setup/dcmrcv /etc/init.d/
        chmod 755 /etc/init.d/dcmrcv

        if command -v chkconfig >/dev/null 2>&1; then
            chkconfig --add dcmrcv
        fi

        if command -v service >/dev/null 2>&1; then
            service dcmrcv start
        else
            /etc/init.d/dcmrcv start
        fi
    else
        echo 'No dcmrcv service file found; skipping dcmrcv service setup.'
    fi
}

# dump the existing database before the upgrade, so the backup required by the first page of
# setup.php already exists when the user gets there. The filename must match the one setup.php checks
# for, which uses PHP's date() (UTC unless date.timezone is set), so ask PHP for the date. The dump is
# written to a temp file and only renamed into place if mysqldump succeeds, so a partial dump can never
# satisfy setup.php's check. An existing backup from today is moved aside, not overwritten.
backup_database() {
    local dbhost="${config[mysqlhost]:-localhost}"
    local dbname="${config[mysqldatabase]:-nidb}"
    local dbuser="${config[mysqluser]:-nidb}"
    local dbpass="${config[mysqlpassword]:-password}"

    local today
    today="$(php -r 'echo date("Y-m-d");' 2>/dev/null)"
    [[ "$today" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] || today="$(date -u +%Y-%m-%d)"
    local backupfile="/nidb/data/nidb-backup-$today.sql"

    local dumpbin
    dumpbin="$(command -v mysqldump || command -v mariadb-dump)"
    if [[ -z "$dumpbin" ]]; then
        echo "WARNING: mysqldump not found; database was NOT backed up. Back it up manually from setup.php."
        return 1
    fi

    # dnf captures a scriptlet's stdout/stderr into a temp file and only prints it after the scriptlet
    # exits, so anything echoed during the dump shows up all at once when it's done. If there is a
    # controlling terminal, write the live progress straight to /dev/tty instead, which dnf doesn't
    # capture. Without a terminal (automation, PackageKit) fall back to stdout.
    local tty=""
    if { : > /dev/tty; } 2>/dev/null; then tty=/dev/tty; fi

    local startmsg="Backing up database [$dbname] to $backupfile (this may take a while)..."
    if [[ -n "$tty" ]]; then echo "$startmsg" > "$tty" 2>/dev/null; else echo "$startmsg"; fi
    mkdir -p /nidb/data

    # pass the credentials in a private defaults file so the password is not visible in the process list
    local credfile tmpfile
    credfile="$(mktemp)" && tmpfile="$(mktemp /nidb/data/nidb-backup-XXXXXX.tmp)" || {
        echo "WARNING: could not create temp files; database was NOT backed up. Back it up manually from setup.php."
        rm -f "$credfile"
        return 1
    }
    chmod 600 "$credfile" "$tmpfile"
    printf '[client]\nhost=%s\nuser=%s\npassword="%s"\n' "$dbhost" "$dbuser" "$dbpass" > "$credfile"

    # show progress. With a terminal: a pv bar if pv is installed, otherwise a status line updated every
    # 2 seconds. Without one: a line on stdout every 30 seconds. The final size isn't known in advance,
    # so this shows the amount dumped and elapsed time, not percent complete.
    local dumpargs=(--defaults-extra-file="$credfile" --max_allowed_packet=1G --single-transaction --compact "$dbname")
    local rc
    if [[ -n "$tty" ]] && command -v pv >/dev/null 2>&1; then
        "$dumpbin" "${dumpargs[@]}" | pv -f -t -b -r 2>"$tty" > "$tmpfile"
        rc=${PIPESTATUS[0]}
        [[ ${PIPESTATUS[1]} -eq 0 ]] || rc=1
    else
        "$dumpbin" "${dumpargs[@]}" > "$tmpfile" &
        local dumppid=$! start=$SECONDS ticks=0 elapsed status
        while kill -0 "$dumppid" 2>/dev/null; do
            sleep 1
            (( ++ticks ))
            if [[ -n "$tty" ]] && (( ticks % 2 == 0 )) || (( ticks % 30 == 0 )); then
                kill -0 "$dumppid" 2>/dev/null || break
                elapsed=$(( SECONDS - start ))
                status="$(printf '  ... %s dumped, %dm%02ds elapsed' "$(du -h "$tmpfile" | cut -f1)" $(( elapsed / 60 )) $(( elapsed % 60 )))"
                if [[ -n "$tty" ]]; then
                    printf '\r%s   ' "$status" > "$tty" 2>/dev/null
                else
                    echo "$status"
                fi
            fi
        done
        [[ -n "$tty" ]] && echo > "$tty" 2>/dev/null
        wait "$dumppid"
        rc=$?
    fi

    if (( rc == 0 )); then
        if [[ -f "$backupfile" ]]; then
            echo "Moving existing $backupfile aside to $backupfile.$(date +%H%M%S)"
            mv -f "$backupfile" "$backupfile.$(date +%H%M%S)"
        fi
        mv -f "$tmpfile" "$backupfile"
        chown nidb:nidb "$backupfile"
        echo "Database backed up to $backupfile ($(du -h "$backupfile" | cut -f1))"
        rm -f "$credfile"
        return 0
    fi

    echo "WARNING: mysqldump failed; database was NOT backed up. Back it up manually from setup.php."
    rm -f "$credfile" "$tmpfile"
    return 1
}

# consolidate /etc/nidb/nidb.cfg into /nidb/nidb.cfg. The web UI reads /etc/nidb/nidb.cfg before
# /nidb/nidb.cfg, so when both exist the /etc copy is usually the one being edited. Keep whichever is
# newer as /nidb/nidb.cfg. If /etc/nidb/nidb.cfg is the older one, it is moved aside (not deleted) so
# it can no longer shadow /nidb/nidb.cfg.
if [[ -f /etc/nidb/nidb.cfg ]]; then
    if [[ ! -f /nidb/nidb.cfg || /etc/nidb/nidb.cfg -nt /nidb/nidb.cfg ]]; then
        echo "Moving newer config /etc/nidb/nidb.cfg to /nidb/nidb.cfg"
        mv -fv /etc/nidb/nidb.cfg /nidb/nidb.cfg
    else
        echo "/etc/nidb/nidb.cfg is older than /nidb/nidb.cfg; moving it to /nidb/nidb.cfg.etc-old"
        mv -fv /etc/nidb/nidb.cfg /nidb/nidb.cfg.etc-old
    fi
    chmod 640 /nidb/nidb.cfg
    rmdir --ignore-fail-on-non-empty /etc/nidb
fi

# find the config file if it exists; migrate to /nidb/nidb.cfg if found elsewhere
for file in "${POSSIBLE_FILES[@]}"; do
    if [[ -f "$file" ]]; then
        new_installation=0
        if [[ "$file" != "/nidb/nidb.cfg" ]]; then
            echo "Migrating config from $file to /nidb/nidb.cfg"
            cp -v "$file" /nidb/nidb.cfg
            chmod 640 /nidb/nidb.cfg
        fi
        CONFIG_FILE="/nidb/nidb.cfg"
        break
    fi
done

# load the config variables if a config file was found
if [[ -n "$CONFIG_FILE" ]]; then
    while IFS= read -r line; do
        # Trim leading/trailing whitespace
        line="$(sed 's/^[[:space:]]*//;s/[[:space:]]*$//' <<< "$line")"

        # Skip comments and empty lines
        [[ -z "$line" || "$line" =~ ^# ]] && continue

        # Match: [key] = value
        if [[ "$line" =~ ^\[([a-zA-Z0-9_]+)\][[:space:]]*=[[:space:]]*(.*)$ ]]; then
            key="${BASH_REMATCH[1]}"
            value="${BASH_REMATCH[2]}"

            # Remove optional surrounding quotes
            value="${value%\"}"
            value="${value#\"}"

            config["$key"]="$value"
            echo "[$key]=$value"
        fi
    done < "$CONFIG_FILE"
fi

if ((new_installation)); then
    echo "This is a NEW installation"
else
    echo "This is an EXISTING installation"
fi

# create link to the mariadb libraries (may or may not be necessary)
echo 'Create libmariadb link...'
ln -sf /lib64/libmariadb.so.3 /lib64/libmysqlclient.so.18

# disable SE Linux
echo 'Disable SE Linux...'
setenforce 0
sed -i s/^SELINUX=.*/SELINUX=disabled/g /etc/selinux/config

# change php.ini settings
echo 'Change php.ini settings...'
sed -i 's/^short_open_tag = .*/short_open_tag = On/g' /etc/php.ini
sed -i 's/^session.gc_maxlifetime = .*/session.gc_maxlifetime = 28800/g' /etc/php.ini
sed -i 's/^memory_limit = .*/memory_limit = 5000M/g' /etc/php.ini
sed -i 's!^;.*upload_tmp_dir = .*!upload_tmp_dir = /nidb/uploadtmp!g' /etc/php.ini
sed -i 's/^upload_max_filesize = .*/upload_max_filesize = 5000M/g' /etc/php.ini
sed -i 's/^max_file_uploads = .*/max_file_uploads = 1000/g' /etc/php.ini
sed -i 's/^;.*max_input_vars = .*/max_input_vars = 1000/g' /etc/php.ini # this line is probably commented out
sed -i 's/^max_input_time = .*/max_input_time = 600/g' /etc/php.ini
sed -i 's/^max_execution_time = .*/max_execution_time = 600/g' /etc/php.ini
sed -i 's/^post_max_size = .*/post_max_size = 5000M/g' /etc/php.ini
sed -i 's/^display_errors = .*/display_errors = Off/g' /etc/php.ini
sed -i 's/^error_reporting = .*/error_reporting = E_ALL \& \~E_DEPRECATED \& \~E_STRICT \& \~E_NOTICE/' /etc/php.ini

# ----- PHP security settings -----
# A drop-in ini that loads after php.ini, so its values win. Rewritten on every install/upgrade;
# local changes go in a file that sorts after it (e.g. zz-local.ini).
# session.cookie_secure is only turned on when [siteurl] is https://. A Secure cookie is never sent
# over plain http, so on an http-only site it would make every login fail.
if [[ "${config[siteurl]:-}" =~ ^[Hh][Tt][Tt][Pp][Ss]:// ]]; then COOKIESECURE=1; else COOKIESECURE=0; fi
echo "Writing PHP security settings (/etc/php.d/99-nidb.ini, cookie_secure=$COOKIESECURE)..."
mkdir -p "$(dirname /etc/php.d/99-nidb.ini)"
cat > /etc/php.d/99-nidb.ini <<EOF
; NiDB PHP security settings - written by the NiDB installer, overwritten on upgrade.
; Put local changes in a file that sorts after this one (e.g. zz-local.ini).

; don't show errors (file paths, SQL) to visitors; they go to the php-fpm error log instead
display_errors = Off
display_startup_errors = Off
log_errors = On

; don't advertise the PHP version in the X-Powered-By header
expose_php = Off

; session cookie: not readable by JavaScript, not sent with cross-site POSTs, session ids only
; accepted from the cookie, and ids the server didn't issue are rejected
session.cookie_httponly = 1
session.cookie_samesite = Lax
session.use_only_cookies = 1
session.use_strict_mode = 1
; 1 only when [siteurl] in nidb.cfg is https:// (re-checked on every upgrade)
session.cookie_secure = $COOKIESECURE

; functions NiDB doesn't use. exec, shell_exec and system are used by NiDB and must stay enabled
disable_functions = dl,popen,proc_open,pcntl_exec,pcntl_fork,pcntl_signal,pcntl_alarm,pcntl_wait,pcntl_waitpid
EOF

# change PHP-fpm users
echo 'Change php-fpm settings...'
sed -i 's/user = apache/user = nidb/' /etc/php-fpm.d/www.conf
sed -i 's/group = apache/group = nidb/' /etc/php-fpm.d/www.conf
sed -i 's/;listen.owner = nobody/listen.owner = nidb/' /etc/php-fpm.d/www.conf
sed -i 's/;listen.group = nobody/listen.group = nidb/' /etc/php-fpm.d/www.conf
sed -i 's/;listen.mode/listen.mode/' /etc/php-fpm.d/www.conf
sed -i 's/listen.acl_users/;listen.acl_users/' /etc/php-fpm.d/www.conf

# enable the MariaDB event scheduler (needed for automatic timeseries partition
# maintenance -- see src/setup/timeseries_partition_maintenance.sql)
echo 'Enabling MariaDB event scheduler...'
mkdir -p /etc/my.cnf.d
cat > /etc/my.cnf.d/nidb-mariadb.cnf <<'EOF'
[mariadb]
event_scheduler=ON
EOF

# ----- Apache hardening for the NiDB docroot -----
# Rewritten on every install/upgrade. For local changes create a separate file that loads after
# this one rather than editing this file.
echo 'Writing Apache settings for NiDB (/etc/httpd/conf.d/nidb.conf)...'
mkdir -p "$(dirname /etc/httpd/conf.d/nidb.conf)"
cat > /etc/httpd/conf.d/nidb.conf <<'EOF'
# NiDB Apache settings - written by the NiDB installer, overwritten on upgrade.
# Put local overrides in a file that sorts after this one (e.g. zz-nidb-local.conf).

# no directory listings anywhere in the docroot
<Directory "/var/www/html">
    Options -Indexes +FollowSymLinks
</Directory>

# web export zips live in [downloaddir], outside the docroot, and are served only by exportdownload.php,
# which checks the user (P1). Block the old public /download path in case a link or directory is still there.
<LocationMatch "(?i)^/download(/|$)">
    Require all denied
</LocationMatch>

# phpMyAdmin is not supported. Any copy left under the docroot is blocked; manage the database
# with a desktop client such as HeidiSQL (over an SSH tunnel) or the mysql command line instead.
<LocationMatch "(?i)^/phpmyadmin">
    Require all denied
</LocationMatch>

# security headers on every response (P14). SAMEORIGIN, not DENY: NiDB frames its own pages
# (requeststatus.php, the file uploader). A full script-src CSP is not possible yet because the
# pages use inline scripts and onclick handlers.
<IfModule mod_headers.c>
    Header always set X-Frame-Options "SAMEORIGIN"
    Header always set Content-Security-Policy "frame-ancestors 'self'; object-src 'none'; base-uri 'self'"
    Header always set X-Content-Type-Options "nosniff"
    Header always set Referrer-Policy "same-origin"
</IfModule>
EOF

# enable and start services
echo 'Enable and start services...'
systemctl enable httpd.service   # enable the apache web service
systemctl enable mariadb.service # enable the MariaDB service
systemctl enable php-fpm.service # enable PHP-FastCGI Process Manager service
systemctl start httpd.service
systemctl start mariadb.service
systemctl start php-fpm.service
# reload so an already-running apache (upgrade) picks up the NiDB settings; skip if the config is broken
apachectl configtest >/dev/null 2>&1 && systemctl reload httpd.service || echo "WARNING: apache config test failed; NiDB Apache settings not loaded. Run: apachectl configtest"
# reload php-fpm so a running server (upgrade) picks up the PHP settings
systemctl reload php-fpm.service

# make sure required ports are accessible through the firewall
echo 'Add ports to firewall...'
firewall-cmd --permanent --add-port=80/tcp
firewall-cmd --permanent --add-port=104/tcp
firewall-cmd --permanent --add-port=104/udp
firewall-cmd --permanent --add-port=8104/tcp
firewall-cmd --permanent --add-port=8104/udp
firewall-cmd --reload

# create nidb user if it does not exist, add nidb to the apache group, and apache to the nidb group
echo 'Add nidb user...'
id -u nidb &>/dev/null || useradd -p "$(openssl passwd -1 password)" nidb
groupadd -f nidb
usermod -a -G apache nidb
usermod -a -G nidb apache
# set nidb as the owner of these directories
chown nidb:nidb /run/php-fpm/www.sock
chown -R nidb:nidb /var/lib/php/session

systemctl restart php-fpm.service

# setup cron jobs
echo 'Installing crontab...'
crontab -u nidb /nidb/setup/crontab.txt

# database stuff
echo 'Set root MariaDB password...'
mysqladmin -uroot password password # set the root password
echo 'Create MariaDB nidb account...'
mysql -uroot -ppassword -e "CREATE USER IF NOT EXISTS 'nidb'@'%' IDENTIFIED BY 'password'; GRANT ALL PRIVILEGES ON *.* TO 'nidb'@'%'; FLUSH PRIVILEGES;"

setup_dcmrcv_service

if ((new_installation)); then
    # create data directories
    echo 'Create data directories and change owner...'
    mkdir -p -m 774 /nidb
    mkdir -p -m 764 /nidb/data
    mkdir -p -m 764 /nidb/data/archive
    mkdir -p -m 764 /nidb/data/backup
    mkdir -p -m 764 /nidb/data/backupstaging
    mkdir -p -m 764 /nidb/data/deleted
    mkdir -p -m 764 /nidb/data/dicomincoming
    mkdir -p -m 764 /nidb/data/download
    mkdir -p -m 764 /nidb/data/ftp
    mkdir -p -m 764 /nidb/data/export
    mkdir -p -m 764 /nidb/data/problem
    mkdir -p -m 764 /nidb/data/tmp
    mkdir -p -m 764 /nidb/data/upload
    mkdir -p -m 764 /nidb/data/uploaded
    mkdir -p -m 764 /nidb/data/uploadstaging

    echo 'Change ownership of /nidb contents...'
    chown -R nidb:nidb /nidb/bin /nidb/lock /nidb/logs /nidb/qcmodules /nidb/setup
    chown nidb:nidb /nidb/*
    chown nidb:nidb /nidb/data
    chown nidb:nidb /nidb/data/archive /nidb/data/backup /nidb/data/backupstaging /nidb/data/deleted /nidb/data/dicomincoming /nidb/data/download /nidb/data/ftp /nidb/data/export /nidb/data/problem /nidb/data/tmp /nidb/data/upload /nidb/data/uploaded /nidb/data/uploadstaging
    chown -R nidb:nidb /var/www/html
else
    echo 'Existing installation detected. RPM changes ownership of key directories to root. Now changing ownership back to nidb'
    chown -R nidb:nidb /var/www/html
    chown nidb:nidb /nidb/*
fi

# NOTE: the old web download link /var/www/html/download is removed (and [downloaddir] pointed at its
# target) by migrate_download_link.sh from the RPM spec's posttrans scriptlet, not here, because on an
# upgrade from an older package that owned the link, RPM erases it AFTER this script runs (P1).

# make sure nidb.cfg is owned by and writeable by the nidb account. settings.php (running as the
# nidb php-fpm user) rewrites this file via WriteConfig(), so it must be nidb-writeable. RPM install
# can leave it root-owned, which breaks saving settings.
echo 'Ensuring nidb.cfg is writeable by the nidb account...'
if [[ -f /nidb/nidb.cfg ]]; then
    chown nidb:nidb /nidb/nidb.cfg
    chmod 640 /nidb/nidb.cfg
fi

# remove deprecated web files left over from previous versions (RPM upgrades do not delete them automatically)
echo 'Removing deprecated web files...'
DEPRECATED_WEB_FILES=(
    "GetRCInst.php"
    "adminassessmentforms.php"
    "assessments.php"
    "calendar_allocations.php"
    "calendar_projects.php"
    "calendar_users.php"
    "drugs.php"
    "f.php"
	"import.php"
    "horizontalchart.php"
    "importcsvdata.php"
    "importexperiment.php"
    "importredcapcsvdata.php"
    "kashi.php"
    "longformat.csv"
    "measures.php"
    "mrqcchecklist_old.php"
    "prescriptions.php"
    "projectassessments.php"
    "projects_ado2dev.php"
    "rcmaninsert.php"
    "series_inlineupdate.php"
    "objectexists.php"
    "stddevchart.php"
    "redcap2ADO.php"
    "redcapimport.php"
    "redcapimportsubjects.php"
    "redcapmaping.php"
    "redcapmapping.php"
    "redcapsubjectsimport.php"
    "redcaptonidb.php"
    "redcaptonidb_Old.php"
    "shortformat.csv"
    "subject_inlineupdate.php"
    "subjectlist.php"
    "validatepath.php"
    "visualization.php"
    "ndarequests.php"
    "system.php"
    "instance.php"
    "vitals.php"
    "register.php"
    "scripts/securimage/example_form.php"
    "scripts/securimage/example_form.ajax.php"
    "xygraph.php"
    "longqc.php"
)
for f in "${DEPRECATED_WEB_FILES[@]}"; do
    rm -f "/var/www/html/$f"
done
# also remove any files explicitly marked as deprecated
rm -f /var/www/html/deprecated_*
# old directories that are no longer shipped and must not stay reachable from the docroot
for d in deprecated tools tus-php-2.4.0 scripts/securimage; do
    rm -rf "/var/www/html/$d"
done

# back up the existing database (upgrades only; a new installation has no database to back up yet)
if ! ((new_installation)); then
    backup_database
fi

touch /nidb/setup/dbupgrade

echo "*****************************************************************************************"
echo "  IMPORTANT!!"
echo "  - Go to http://localhost/setup.php to finish the upgrade process!!"
echo "  - If needed, edit /etc/systemd/system/dcmrcv.service to reflect the correct dicomincoming path."
echo "*****************************************************************************************"
