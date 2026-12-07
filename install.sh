#!/usr/bin/env bash
set -Eeuo pipefail
umask 027
if [[ $EUID -ne 0 ]]; then echo 'Jalankan: sudo bash install.sh'; exit 1; fi
cd -- "$(dirname -- "$0")"
for cmd in php psql runuser openssl apache2ctl; do command -v "$cmd" >/dev/null || { echo "Tidak ditemukan: $cmd"; exit 1; }; done
php -r 'exit(extension_loaded("pdo_pgsql")?0:1);' || { echo 'PDO PostgreSQL belum aktif.'; exit 1; }
systemctl is-active --quiet apache2 && systemctl is-active --quiet postgresql || { echo 'Apache atau PostgreSQL belum aktif.'; exit 1; }
if [[ -e /var/www/html/sia || -e /etc/sia-web ]]; then echo 'Folder /var/www/html/sia atau /etc/sia-web sudah ada. Instalasi dihentikan agar tidak menimpa file.'; exit 1; fi
if [[ $(runuser -u postgres -- psql -XAt -d sia -c "SELECT count(*) FROM pg_roles WHERE rolname='sia_web_crud'") != 0 ]]; then echo 'Role sia_web_crud sudah ada. Instalasi dihentikan agar tidak mengubah role lama.'; exit 1; fi
read -r -s -p 'Buat password login website admin (minimal 12 karakter): ' ADMIN; echo
read -r -s -p 'Ulangi password admin: ' CONFIRM; echo
[[ ${#ADMIN} -ge 12 && ${#ADMIN} -le 72 && "$ADMIN" == "$CONFIRM" ]] || { echo 'Password harus sama dan panjang 12–72 karakter.'; exit 1; }
unset CONFIRM
AKADEMIK=$(openssl rand -hex 12); KEUANGAN=$(openssl rand -hex 12); DBPASS=$(openssl rand -hex 32)
# All changes to roles/grants are transactional. Existing data/schema/roles are not altered.
runuser -u postgres -- psql -X -v ON_ERROR_STOP=1 -d sia <<SQL
BEGIN;
CREATE ROLE sia_web_crud LOGIN PASSWORD '$DBPASS' NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION;
GRANT CONNECT ON DATABASE sia TO sia_web_crud;
GRANT USAGE ON SCHEMA akademik, keuangan TO sia_web_crud;
GRANT SELECT, INSERT, UPDATE, DELETE ON akademik.mahasiswa, akademik.mata_kuliah, akademik.krs, akademik.tugas_idx_pesanan_20261116, akademik.tugas_idx_hasil_uji_20261116, keuangan.tagihan TO sia_web_crud;
GRANT USAGE, SELECT ON SEQUENCE akademik.tugas_idx_pesanan_20261116_id_seq, keuangan.tagihan_id_tagihan_seq TO sia_web_crud;
COMMIT;
SQL
# Test actual login without altering rows.
if ! PGPASSWORD="$DBPASS" psql -X -h 127.0.0.1 -U sia_web_crud -d sia -v ON_ERROR_STOP=1 -c 'SELECT count(*) FROM akademik.mahasiswa;' >/dev/null; then
 echo 'Koneksi akun website gagal. Membatalkan role baru.'
 runuser -u postgres -- psql -X -v ON_ERROR_STOP=1 -d sia -c 'DROP OWNED BY sia_web_crud; DROP ROLE sia_web_crud;'
 exit 1
fi
install -d -m 0750 -o root -g www-data /etc/sia-web
# Send passwords through stdin rather than command arguments. No plain-text web passwords stored.
printf '%s\n' "$DBPASS" "$ADMIN" "$AKADEMIK" "$KEUANGAN" | php -r '
$a=explode("\n",stream_get_contents(STDIN));
$c=["db_user"=>"sia_web_crud","db_password"=>$a[0],"users"=>[]];
foreach(["admin","akademik","keuangan"] as $i=>$role){$c["users"][$role]=["role"=>$role,"hash"=>password_hash($a[$i+1],PASSWORD_DEFAULT)];}
echo "<?php\nreturn ".var_export($c,true).";\n";
' > /etc/sia-web/config.php
chown root:www-data /etc/sia-web/config.php; chmod 0640 /etc/sia-web/config.php
install -d -m 0755 /var/www/html/sia
install -m 0644 public/index.php public/style.css /var/www/html/sia/
php -l /var/www/html/sia/index.php
apache2ctl configtest
# Verify the web server serves PHP instead of raw source.
if command -v curl >/dev/null; then
 if ! curl -fsS http://127.0.0.1/sia/index.php | grep -q 'Selamat datang'; then echo 'Peringatan: halaman login belum terverifikasi. Cek Apache dan PHP.'; fi
fi
printf '\nINSTALASI SELESAI\nURL Ubuntu: http://127.0.0.1/sia/\nLogin admin: admin (password yang baru dibuat)\nLogin akademik: akademik / %s\nLogin keuangan: keuangan / %s\nSimpan kedua password ini secara pribadi.\n' "$AKADEMIK" "$KEUANGAN"
unset ADMIN AKADEMIK KEUANGAN DBPASS
