SIA MANAGEMENT SYSTEM — PHP 8.3 / PostgreSQL 16
================================================
Database existing: sia. No import, no DROP TABLE, no seed data.

INSTALL (Mac terminal, not SSH):
  cd ~/Downloads
  scp -P 2222 sia-web.zip alif@127.0.0.1:/home/alif/
  ssh -p 2222 alif@127.0.0.1

Ubuntu SSH terminal:
  cd ~
  # If unzip is absent: sudo apt install unzip
  unzip sia-web.zip
  cd sia-web
  sudo bash install.sh

Choose a private admin password, 12–72 characters. Save the generated
akademik and keuangan account passwords printed at the end. These are
website accounts, not the original PostgreSQL roles. The installer
creates a separate, non-superuser DB role sia_web_crud with DML grants
on exactly the six existing tables and usage on their two sequences.
Existing postgres, app_akademik and staf_keuangan roles are unchanged.

ACCESS (new Mac Terminal tab; keep it open):
  ssh -p 2222 -N -L 8080:127.0.0.1:80 alif@127.0.0.1
  # In browser: http://127.0.0.1:8080/sia/
  # If port 8080 is occupied, use 8081 instead in both places.
  # Ctrl+C closes the tunnel; VM must be running.

FEATURES
admin: all six tables, including both index-practical tables.
akademik: mahasiswa, mata_kuliah, krs.
keuangan: tagihan only.
Role checks are application-side; connection uses restricted DB role.
Dashboard live counts; search; exact status/semester filter where relevant;
pagination 20 rows; insert/edit/delete with confirmation; foreign-key
select fields for KRS; server-side validation; CSRF tokens; prepared
statements; hashed app passwords and server-side sessions.
KRS ID manual (no sequence in provided schema); tagihan and pesanan ID
use existing defaults. Tagihan NIM has no FK and may be empty. Empty
optional fields become SQL NULL. The two lab tables are admin-only and
editing them can affect the prior index assignment results. Existing
schemas with no tables are not populated. No public internet hosting
is configured; the intended access is via localhost SSH tunnel.

CHECKS
  sudo systemctl is-active apache2 postgresql
  curl -I http://127.0.0.1/sia/
  sudo tail -n 30 /var/log/apache2/error.log
If DB login fails, inspect pg_hba.conf and listen_addresses; do not
open the PostgreSQL port publicly. Installer normally requires no
changes to pg_hba.conf on standard Ubuntu PostgreSQL installations.
If installation stopped midway after creating the role, inspect the
role and directories before rerunning; it refuses to overwrite them.

TEST WITH TEMPORARY DATA ONLY
Login as admin, verify counts, add a new unique test NIM and name,
edit the test record, then delete it. Add a temporary mata_kuliah and
KRS only if needed; remove KRS before deleting the parent rows.
Do not modify existing student or lab records just to test the app.
Test logging in as akademik and keuangan and confirm access boundaries.
No real database integration test has been run from the creation sandbox.
