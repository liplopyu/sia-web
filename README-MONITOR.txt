SIA — Query Performance update (PostgreSQL 16 / PHP 8.3)

Update installation already running at /var/www/html/sia. Do not rerun install.sh.
Mac: scp -P 2222 ~/Downloads/sia-monitor-update.zip alif@127.0.0.1:/home/alif/
Ubuntu: cd ~ && unzip sia-monitor-update.zip
Ubuntu: cd ~/sia-monitor-update && sudo bash update-monitor.sh
Confirm y only if a PostgreSQL restart is requested and no user is accessing the app.
The updater refuses to replace changed original files, backs up old files under /var/backups,
creates pg_stat_statements if necessary, and tests access using the existing web database role.
It does not recreate accounts, change passwords, modify business tables or reset statistics.

Login admin > Query Performance. Use the website to generate query activity; reload the page.
All query timings are execution time in ms from PostgreSQL, not browser latency.
Slow threshold is configurable and based on mean execution time per normalized SQL pattern.
Index counters cover all roles in the six tables. A sequential scan is not necessarily bad.
Baseline is stored in admin session; before = cumulative average at snapshot; after = delta average.
Compare like workloads. No automatic indexing, arbitrary SQL execution or statistic resets.
Snapshot comparison may be invalidated if statistics are reset or evicted. No fake data.

Sync source repo after successful deployment:
  cp ~/sia-monitor-update/public/{index.php,style.css,monitoring.php} ~/sia-web/public/
  cp ~/sia-monitor-update/{update-monitor.sh,README-MONITOR.txt} ~/sia-web/
  cd ~/sia-web
  git add public/index.php public/style.css public/monitoring.php update-monitor.sh README-MONITOR.txt
  git diff --cached --stat
  git commit -m "Add admin query performance monitoring"
  git push origin main
  git pull origin main
Never commit /etc/sia-web/config.php or data dumps.
Original installer is for fresh installations; if using it on a new VM, run update-monitor.sh afterwards.

If deployment must be rolled back, restore index.php and style.css from the backup path printed by the updater.
The installed pg_stat_statements extension can remain; no stats need to be reset.
If the updater cannot start PostgreSQL after changing preload libraries, consult logs and restore the previous setting
before attempting another restart. Do not delete database files.
