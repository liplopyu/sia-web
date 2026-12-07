<?php
declare(strict_types=1);
// Included only after the existing website has authenticated the admin.
if (!defined('SIA_MONITOR_INTERNAL')) {http_response_code(404);exit;}
function monitorRead(PDO $db): array {
    $info=$db->query('SELECT stats_reset::text AS reset_at, dealloc FROM public.pg_stat_statements_info')->fetch();
    $rows=$db->query(<<<'SQL'
SELECT queryid::text AS id, query, calls, total_exec_time, mean_exec_time, max_exec_time, rows, shared_blks_hit, shared_blks_read
FROM public.pg_stat_statements
WHERE dbid=(SELECT oid FROM pg_database WHERE datname=current_database())
  AND userid=(SELECT oid FROM pg_roles WHERE rolname=current_user)
  AND toplevel AND calls>0
  AND query ~* '^[[:space:]]*(select|insert|update|delete)[[:space:]]'
  AND query !~* '(pg_stat_statements|pg_stat_user_tables|pg_stat_user_indexes)'
ORDER BY mean_exec_time DESC
SQL)->fetchAll();
    $indexes=$db->query(<<<'SQL'
SELECT t.schemaname, t.relname, t.seq_scan, t.idx_scan, t.seq_tup_read,
       COALESCE(i.index_count,0) AS index_count
FROM pg_stat_user_tables t
LEFT JOIN (SELECT relid, count(*) AS index_count FROM pg_stat_user_indexes GROUP BY relid) i ON i.relid=t.relid
WHERE (t.schemaname='akademik' AND t.relname IN ('mahasiswa','mata_kuliah','krs','tugas_idx_pesanan_20261116','tugas_idx_hasil_uji_20261116'))
   OR (t.schemaname='keuangan' AND t.relname='tagihan')
ORDER BY t.schemaname,t.relname
SQL)->fetchAll();
    return ['info'=>$info,'rows'=>$rows,'indexes'=>$indexes];
}
function monitorSnapshot(array $data): array {
    $stats=[];
    foreach($data['rows'] as $r){$stats[$r['id']]=['calls'=>(int)$r['calls'],'total'=>(float)$r['total_exec_time']];}
    return ['at'=>gmdate('Y-m-d H:i:s').' UTC','info'=>$data['info'],'stats'=>$stats];
}
function monitorCompare(array $data,?array $base): array {
    if(!$base)return ['message'=>'','rows'=>[]];
    if($base['info']!==$data['info'])return ['message'=>'Statistik direset atau sebagian entri dikeluarkan dari cache PostgreSQL. Simpan baseline baru.','rows'=>[]];
    $rows=[];
    foreach($data['rows'] as $r){$b=$base['stats'][$r['id']]??['calls'=>0,'total'=>0];$n=(int)$r['calls']-$b['calls'];$ms=(float)$r['total_exec_time']-$b['total'];
        if($n<0||$ms<0)return ['message'=>'Counter statistik berubah. Simpan baseline baru.','rows'=>[]];
        if($n>0)$rows[]=['query'=>$r['query'],'before'=>$b['calls']?$b['total']/$b['calls']:null,'after'=>$ms/$n,'calls'=>$n];
    }
    usort($rows,fn($a,$b)=>$b['after']<=>$a['after']);
    return ['message'=>'','rows'=>$rows];
}
function monitorNumber($n,int $dec=2): string {return number_format((float)$n,$dec,',','.');}
function monitorRender(?array $data,string $error): void {
    $threshold=(int)val($_GET,'threshold','100');if(!in_array($threshold,[10,50,100,250,500,1000],true))$threshold=100;
    $sort=val($_GET,'sort','avg');$sortFields=['avg'=>'mean_exec_time','max'=>'max_exec_time','total'=>'total_exec_time','calls'=>'calls'];if(!isset($sortFields[$sort]))$sort='avg';
    $slowOnly=val($_GET,'slow')==='1';
?>
<div class="section-heading page-title"><div><span class="eyebrow">Administrasi database</span><h1>Query performance</h1><p>Statistik eksekusi SQL aktual · PostgreSQL · khusus admin.</p></div><a class="secondary" href="<?=e(url(['action'=>'monitor','threshold'=>$threshold,'sort'=>$sort,'slow'=>$slowOnly?'1':'0']))?>">↻ Muat ulang</a></div>
<?php if(!$data):?><div class="alert error">Monitoring belum tersedia. <?=e($error)?> Pastikan pg_stat_statements sudah diaktifkan melalui update-monitor.sh.</div><?php return;endif;
$rows=$data['rows'];$calls=0;$total=0.0;$max=0.0;$slow=0;foreach($rows as $r){$calls+=(int)$r['calls'];$total+=(float)$r['total_exec_time'];$max=max($max,(float)$r['max_exec_time']);if((float)$r['mean_exec_time']>=$threshold)$slow++;}
$cards=[['Eksekusi tercatat',monitorNumber($calls,0),'Jumlah eksekusi, bukan jumlah halaman'],['Rata-rata tertimbang',($calls?monitorNumber($total/$calls).' ms':'—'),'Total waktu / jumlah eksekusi'],['Pola query lambat',monitorNumber($slow,0),'Rata-rata ≥ '.$threshold.' ms'],['Eksekusi terlama',($calls?monitorNumber($max).' ms':'—'),'Maksimum sejak statistik dikumpulkan']];
?>
<div class="stats monitor-stats"><?php foreach($cards as $i=>$c):?><div class="stat"><div class="stat-top"><span class="stat-icon"><?=e(['Q','μ','!','↑'][$i])?></span></div><span class="stat-label"><?=e($c[0])?></span><strong><?=e($c[1])?></strong><small><?=e($c[2])?></small></div><?php endforeach;?></div>
<div class="alert note monitor-note">Hanya SQL dari akun database website SIA; statistik bersifat kumulatif dan dapat mencakup eksekusi akun tersebut di luar website. Waktu di bawah tidak termasuk jaringan Cloudflare atau rendering PHP. Data lama dapat hilang jika PostgreSQL membuang entri statistik.</div>
<section class="panel monitor-panel"><div class="section-heading"><div><h2>Ranking query</h2><p><?=count($rows)?> pola SQL tercatat · parameter biasanya ditampilkan sebagai $1, $2.</p></div><span class="pill"><span class="dot"></span> PostgreSQL</span></div>
<form method="get" class="monitor-filters"><input type="hidden" name="action" value="monitor"><label>Batas lambat<select name="threshold"><?php foreach([10,50,100,250,500,1000] as $v):?><option value="<?=$v?>" <?=$v===$threshold?'selected':''?>><?=$v?> ms</option><?php endforeach;?></select></label><label>Urutkan<select name="sort"><?php foreach(['avg'=>'Rata-rata terlama','max'=>'Eksekusi maksimum','total'=>'Total waktu terbesar','calls'=>'Paling sering'] as $v=>$label):?><option value="<?=e($v)?>" <?=$sort===$v?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></label><label>Tampilkan<select name="slow"><option value="0" <?=!$slowOnly?'selected':''?>>Semua query</option><option value="1" <?=$slowOnly?'selected':''?>>Hanya lambat</option></select></label><button class="primary">Terapkan</button></form>
<?php $field=$sortFields[$sort];usort($rows,fn($a,$b)=>(float)$b[$field]<=>(float)$a[$field]);if($slowOnly)$rows=array_values(array_filter($rows,fn($r)=>(float)$r['mean_exec_time']>=$threshold));?>
<div class="table-wrap"><table class="monitor-table"><thead><tr><th>SQL</th><th>Eksekusi</th><th>Rata-rata</th><th>Maksimum</th><th>Total</th><th>Blok dibaca</th><th>Status</th></tr></thead><tbody><?php foreach(array_slice($rows,0,50) as $r):?><tr><td><code class="sql-code"><?=e($r['query'])?></code></td><td><?=monitorNumber($r['calls'],0)?></td><td><?=monitorNumber($r['mean_exec_time'])?> ms</td><td><?=monitorNumber($r['max_exec_time'])?> ms</td><td><?=monitorNumber($r['total_exec_time'])?> ms</td><td><?=monitorNumber($r['shared_blks_read'],0)?></td><td><span class="monitor-tag <?=((float)$r['mean_exec_time']>=$threshold)?'is-slow':'is-ok'?>"><?=((float)$r['mean_exec_time']>=$threshold)?'Lambat':'Di bawah batas'?></span></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="7" class="empty">Belum ada query yang cocok. Buka dashboard atau lakukan pencarian data, lalu muat ulang.</td></tr><?php endif;?></tbody></table></div><p class="monitor-caption">Menampilkan maksimal 50 pola. Blok dibaca berarti blok yang tidak ditemukan di shared buffer PostgreSQL, bukan pasti pembacaan disk fisik. Batas lambat merupakan ambang pilihan, bukan standar mutlak.</p></section>
<section class="panel monitor-panel"><div class="section-heading"><div><h2>Penggunaan indeks</h2><p>Counter pemindaian semua akun pada enam tabel SIA (bukan hanya website).</p></div></div><div class="table-wrap"><table><thead><tr><th>Tabel</th><th>Sequential scan</th><th>Index scan</th><th>Jumlah indeks</th><th>Baris dibaca Seq Scan</th></tr></thead><tbody><?php foreach($data['indexes'] as $r):?><tr><td><?=e($r['schemaname'].'.'.$r['relname'])?></td><td><?=monitorNumber($r['seq_scan'],0)?></td><td><?=$r['idx_scan']===null?'—':monitorNumber($r['idx_scan'],0)?></td><td><?=monitorNumber($r['index_count'],0)?></td><td><?=monitorNumber($r['seq_tup_read'],0)?></td></tr><?php endforeach;?></tbody></table></div><p class="monitor-caption">Seq Scan tidak selalu buruk, terutama untuk tabel kecil atau query yang membaca banyak baris. Counter ini tidak membuktikan rencana eksekusi query tertentu.</p></section>
<section class="panel monitor-panel"><div class="section-heading"><div><h2>Bandingkan sebelum &amp; sesudah</h2><p>Simpan snapshot, ulangi beban yang sama setelah optimasi, lalu muat ulang.</p></div><form method="post" action="<?=e(url(['action'=>'monitor']))?>"><?=token()?><input type="hidden" name="op" value="monitor_baseline"><button class="secondary">Simpan baseline baru</button></form></div>
<?php $base=$_SESSION['monitor_baseline']??null;$comp=monitorCompare($data,$base);if(!$base):?><p class="monitor-caption">Belum ada baseline. Snapshot disimpan dalam sesi admin ini, tidak mereset statistik database.</p><?php else:?><p class="monitor-caption">Baseline: <?=e($base['at'])?> · Sebelum = rata-rata kumulatif ketika snapshot; sesudah = rata-rata eksekusi sejak snapshot. Bukan eksperimen terkontrol otomatis.</p><?php if($comp['message']):?><div class="alert note"><?=e($comp['message'])?></div><?php elseif(!$comp['rows']):?><p class="monitor-caption">Belum ada eksekusi baru setelah snapshot.</p><?php else:?><div class="table-wrap"><table class="monitor-table"><thead><tr><th>SQL</th><th>Sebelum</th><th>Sesudah</th><th>Eksekusi baru</th><th>Perubahan</th></tr></thead><tbody><?php foreach(array_slice($comp['rows'],0,50) as $r):?><tr><td><code class="sql-code"><?=e($r['query'])?></code></td><td><?=$r['before']===null?'—':monitorNumber($r['before']).' ms'?></td><td><?=monitorNumber($r['after'])?> ms</td><td><?=monitorNumber($r['calls'],0)?></td><td><?=$r['before']!==null&&$r['before']>0?monitorNumber(($r['after']/$r['before']-1)*100,1).'%':'—'?></td></tr><?php endforeach;?></tbody></table></div><?php endif;endif;?></section>
<?php }
