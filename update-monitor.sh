#!/usr/bin/env bash
set -Eeuo pipefail
umask 027
[[ $EUID == 0 ]] || { echo 'Jalankan: sudo bash update-monitor.sh'; exit 1; }
cd -- "$(dirname -- "$0")"
web=/var/www/html/sia
[[ -f "$web/index.php" && -f "$web/style.css" && -f /etc/sia-web/config.php ]] || { echo 'Instalasi SIA lama belum ditemukan.'; exit 1; }
for cmd in php psql runuser systemctl sha256sum; do command -v "$cmd" >/dev/null || { echo "Tidak ditemukan: $cmd"; exit 1; }; done
for file in index.php monitoring.php; do php -l "public/$file"; done
# Refuse to overwrite local changes to the existing app.
for item in 'index.php 5967bf8655e069d54dec56a8b54e8f90ae97dbea7cef233065810c5e8639cb84' 'style.css 846fda6a7df9bd52f26797505a5a7bb100e1528c1d806459dbd0a1f738fbeade'; do
 read -r file original <<< "$item"
 current=$(sha256sum "$web/$file" | cut -d' ' -f1)
 incoming=$(sha256sum "public/$file" | cut -d' ' -f1)
 [[ $current == "$original" || $current == "$incoming" ]] || { echo "File $web/$file berbeda dari versi asli. Update dihentikan agar perubahan lokal tidak tertimpa."; exit 1; }
done
if [[ -e "$web/monitoring.php" ]] && ! cmp -s "$web/monitoring.php" public/monitoring.php; then echo 'monitoring.php lokal sudah ada dan berbeda. Update dihentikan.'; exit 1; fi
pg(){ runuser -u postgres -- psql -X -v ON_ERROR_STOP=1 -d sia "$@"; }
systemctl is-active --quiet postgresql && systemctl is-active --quiet apache2 || { echo 'PostgreSQL atau Apache tidak aktif.'; exit 1; }
[[ $(pg -Atc "SELECT count(*) FROM pg_available_extensions WHERE name='pg_stat_statements'") == 1 ]] || { echo 'Extension pg_stat_statements belum tersedia di server. Jangan instal ulang SIA; periksa paket PostgreSQL 16 dahulu.'; exit 1; }
[[ $(pg -Atc "SELECT count(*) FROM pg_extension e JOIN pg_namespace n ON n.oid=e.extnamespace WHERE e.extname='pg_stat_statements' AND n.nspname<>'public'") == 0 ]] || { echo 'Extension berada pada schema selain public. Update membutuhkan penyesuaian manual.'; exit 1; }
libs=$(pg -Atc 'SHOW shared_preload_libraries')
if ! grep -Eq '(^|,)[[:space:]]*"?(\$libdir/)?pg_stat_statements"?[[:space:]]*(,|$)' <<< "$libs"; then
 if [[ $(pg -Atc "SELECT pending_restart FROM pg_settings WHERE name='shared_preload_libraries'") == t ]]; then echo 'Ada perubahan shared_preload_libraries yang belum diterapkan. Periksa konfigurasi sebelum restart.'; exit 1; fi
 # Also detect config changes that have not been reloaded yet.
 filelibs=$(pg -Atc "SELECT setting FROM pg_file_settings WHERE name='shared_preload_libraries' AND error IS NULL ORDER BY seqno DESC LIMIT 1")
 if [[ -n "$filelibs" && "$filelibs" != "$libs" ]]; then echo 'Konfigurasi library pada file berbeda dari runtime. Periksa sebelum mengubah.'; exit 1; fi
 echo 'pg_stat_statements belum dimuat. PostgreSQL perlu restart sekali; website akan terputus sementara.'
 read -r -p 'Lanjut saat tidak ada pengguna aktif? [y/N] ' answer
 [[ $answer == y || $answer == Y ]] || { echo 'Dibatalkan tanpa mengubah konfigurasi.'; exit 1; }
 newlibs=${libs:+$libs,}pg_stat_statements
 pg -v libs="$newlibs" <<'SQL'
ALTER SYSTEM SET shared_preload_libraries = :'libs';
SQL
 systemctl restart postgresql
fi
[[ $(pg -Atc 'SHOW compute_query_id') != off ]] || { echo 'compute_query_id=off. Perlu diubah ke auto/on oleh administrator.'; exit 1; }
pg -c 'CREATE EXTENSION IF NOT EXISTS pg_stat_statements WITH SCHEMA public;'
# Verify access through the actual non-superuser web account without displaying its password.
runuser -u www-data -- php <<'PHP'
<?php
try {
 $c=require '/etc/sia-web/config.php';
 $db=new PDO('pgsql:host=127.0.0.1;port=5432;dbname=sia;connect_timeout=5',$c['db_user'],$c['db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $db->query('SELECT 1 FROM public.pg_stat_statements LIMIT 1')->fetchAll();
 $db->query('SELECT stats_reset, dealloc FROM public.pg_stat_statements_info')->fetchAll();
 $db->query('SELECT seq_scan, idx_scan FROM pg_stat_user_tables LIMIT 1')->fetchAll();
 echo "Akses monitoring dengan akun website: OK\n";
} catch(Throwable $e){fwrite(STDERR,"Akses monitoring gagal. SQLSTATE: ".$e->getCode()."\n");exit(1);}
PHP
backup=$(mktemp -d /var/backups/sia-monitor.XXXXXXXX)
cp -a "$web/index.php" "$web/style.css" "$backup/"
if [[ -e "$web/monitoring.php" ]]; then cp -a "$web/monitoring.php" "$backup/"; fi
# Install the dependency first; no change to config.php or database data.
install -m 0644 public/monitoring.php "$web/monitoring.php"
install -m 0644 public/style.css "$web/style.css"
install -m 0644 public/index.php "$web/index.php"
php -l "$web/index.php"
echo "Backup website: $backup"
echo 'UPDATE MONITORING SELESAI — login sebagai admin, buka menu Query Performance.'
