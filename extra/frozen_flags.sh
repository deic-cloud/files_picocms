#!/bin/sh
#
# frozen_flags.sh [--full] - make frozen (published) datasets immutable on disk. Run by root's cron.
#
# Nextcloud keeps frozen datasets (listed in the catalogue, or with a DOI) read-only inside Nextcloud.
# Anything that writes on the disk past Nextcloud as the web server's user - e.g. rsync, scp and sftp
# (files_sharding's SSH access) - is not stopped by that, so the file system must stop it: each frozen
# dataset gets the system-immutable attribute, recursively. Only root can set or clear it.
#   FreeBSD: chflags -R schg   (ZFS does not support the user flag uchg; urdonly lets renames,
#                               deletions and new files through)
#   Linux:   chattr -R +i      (ext4, XFS, ZFS on Linux)
#
# Nextcloud decides WHAT is frozen (occ files_picocms:frozen-paths); this script sets the attribute on
# new entries and clears it from entries no longer frozen, remembering what it set in $STATE.
# --full re-applies it to every frozen entry (nightly: repairs attributes cleared by hand).
#
# Side effect: nobody but root can change or delete a frozen dataset on disk - deleting its owner's
# account fails on it until the attribute is cleared (chflags -R noschg / chattr -R -i <path>).
#
# Settings (optional): /usr/local/etc/frozen_flags.conf, sh syntax - WEBROOT, WWW_USER, PHP, STATE.
# cron, e.g.:  */5 * * * * root /usr/local/sbin/frozen_flags.sh
#              40 3 * * * root /usr/local/sbin/frozen_flags.sh --full

PATH=/sbin:/bin:/usr/sbin:/usr/bin:/usr/local/sbin:/usr/local/bin
case "$(uname -s)" in
	FreeBSD) WEBROOT=/usr/local/www/nextcloud; WWW_USER=www;      STATE=/var/db/frozen_flags.list
	         set_imm()   { chflags -R schg "$1"; }
	         clear_imm() { chflags -R noschg "$1"; }
	         lock()      { lockf -s -t 0 9 2>/dev/null; } ;;
	Linux)   WEBROOT=/var/www/nextcloud;       WWW_USER=www-data; STATE=/var/lib/frozen_flags.list
	         set_imm()   { chattr -R +i "$1"; }
	         clear_imm() { chattr -R -i "$1"; }
	         lock()      { flock -n 9; } ;;
	*) echo "frozen_flags: unsupported system" >&2; exit 1 ;;
esac
PHP=php
[ -r /usr/local/etc/frozen_flags.conf ] && . /usr/local/etc/frozen_flags.conf
LOCK=/var/run/frozen_flags.lock
full=0; [ "$1" = "--full" ] && full=1
occ() { sudo -u "$WWW_USER" "$PHP" "$WEBROOT/occ" "$@"; }

exec 9>"$LOCK"
lock || exit 0   # one run at a time

datadir=$(occ config:system:get datadirectory 2>/dev/null)
[ -d "$datadir" ] || exit 0
new=$(mktemp /tmp/frozen_flags.XXXXXX) || exit 1
if ! occ files_picocms:frozen-paths > "$new" 2>/dev/null; then
	rm -f "$new"; exit 0        # app missing or Nextcloud unavailable: change nothing
fi
touch "$STATE"
n_set=0; n_clr=0
# only paths inside some user's files folder: <datadir>/<uid>/files[/...]
ok_path() { case "$1" in "$datadir"/*/files|"$datadir"/*/files/*) [ -e "$1" ] && [ ! -L "$1" ];; *) false;; esac; }

# first clear what is no longer frozen, then set: a cleared folder may hold another frozen dataset
while IFS= read -r p; do
	[ -n "$p" ] || continue
	if ! grep -qxF "$p" "$new"; then
		[ -e "$p" ] && clear_imm "$p" && n_clr=$((n_clr + 1))
	fi
done < "$STATE"
[ $n_clr -gt 0 ] && full=1
while IFS= read -r p; do
	[ -n "$p" ] && ok_path "$p" || continue
	if [ $full = 1 ] || ! grep -qxF "$p" "$STATE"; then
		set_imm "$p" && n_set=$((n_set + 1)) || logger -t frozen_flags "setting immutable failed: $p"
	fi
done < "$new"
# keep only what is frozen and flagged now
grep -v '^$' "$new" | while IFS= read -r p; do ok_path "$p" && echo "$p"; done > "$STATE.tmp" && mv "$STATE.tmp" "$STATE"
rm -f "$new"
[ $((n_set + n_clr)) = 0 ] || logger -t frozen_flags "immutable: $n_set set$([ $full = 1 ] && echo ' (full run)'), $n_clr cleared; $(wc -l < "$STATE" | tr -d ' ') frozen"
