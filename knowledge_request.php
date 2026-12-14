<?php
declare(strict_types=1);
require 'kms_functions.php';

$user=kms_require_role(['customer','seller','staff','manager','admin']);
$cats=$pdoKms->query("SELECT id,name FROM kms_categories WHERE is_active=1 ORDER BY name")->fetchAll();
$employees=employee_users($pdo);
$msg='';$err='';

if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf();
  $handled=false;$act=$_POST['action']??'';
  if($act==='cancel'||$act==='start'){
    $handled=true;$rid0=(int)($_POST['request_id']??0);
    $q0=$pdoKms->prepare('SELECT * FROM kms_knowledge_requests WHERE id=?');$q0->execute([$rid0]);$r0=$q0->fetch();
    if($act==='cancel'&&$r0&&(int)$r0['requester_user_id']===(int)$user['id']&&in_array($r0['status'],['open','in_progress'],true)){
      $pdoKms->prepare("UPDATE kms_knowledge_requests SET status='cancelled',resolved_at=NOW() WHERE id=?")->execute([$rid0]);
      if($r0['assigned_to_user_id']) kms_request_notify((int)$r0['assigned_to_user_id'],'Permintaan pengetahuan dibatalkan','Pemohon membatalkan "'.$r0['title'].'".',$rid0);
      $msg='Request dibatalkan.';
    }elseif($act==='start'&&$r0&&(int)$r0['assigned_to_user_id']===(int)$user['id']&&$r0['status']==='open'){
      $pdoKms->prepare("UPDATE kms_knowledge_requests SET status='in_progress' WHERE id=?")->execute([$rid0]);
      kms_request_notify((int)$r0['requester_user_id'],'Permintaan pengetahuan sedang dikerjakan','"'.$r0['title'].'" mulai dikerjakan.',$rid0);
      $msg='Status: dikerjakan.';
    }else $err='Aksi tidak diizinkan.';
  }
  $title=trim($_POST['title']??'');$desc=trim($_POST['description']??'');$priority=$_POST['priority']??'medium';$cat=(int)($_POST['category_id']??0);$ass=(int)($_POST['assigned_to_user_id']??0);
  if($handled){}elseif($title===''||$desc==='') $err='Title dan description wajib diisi.';
  elseif(!in_array($priority,['low','medium','high','urgent'],true)) $err='Priority tidak valid.';
  else{
    $assignee=user_has_any_role(['manager','admin'])?$ass:0;
    $pdoKms->prepare("INSERT INTO kms_knowledge_requests(requester_user_id,category_id,title,description,priority,status,assigned_to_user_id) VALUES(?,?,?,?,?,'open',?)")->execute([$user['id'],$cat?:null,$title,$desc,$priority,$assignee?:null]);
    $rid=(int)$pdoKms->lastInsertId();
    if($assignee) notify($pdo,$assignee,'knowledge_request','Knowledge request baru',"Request baru: {$title}.",'kms_request',$rid);
    $msg='Request berhasil dikirim.';
  }
}

$stmt=$pdoKms->prepare("SELECT r.*,c.name category_name,k.title kn_title,k.status kn_status FROM kms_knowledge_requests r LEFT JOIN kms_categories c ON c.id=r.category_id LEFT JOIN kms_knowledge_items k ON k.id=r.resolved_knowledge_id WHERE r.requester_user_id=? ORDER BY r.created_at DESC");$stmt->execute([$user['id']]);$mine=$stmt->fetchAll();
$stmt=$pdoKms->prepare("SELECT r.*,c.name category_name FROM kms_knowledge_requests r LEFT JOIN kms_categories c ON c.id=r.category_id WHERE r.assigned_to_user_id=? AND r.status IN ('open','in_progress') ORDER BY FIELD(r.priority,'urgent','high','medium','low'),r.created_at");$stmt->execute([$user['id']]);$assigned=$stmt->fetchAll();
$unames=[];foreach($pdo->query('SELECT id,name FROM users')->fetchAll() as $u0)$unames[(int)$u0['id']]=$u0['name'];
$stLabel=['open'=>'Terbuka','in_progress'=>'Dikerjakan','fulfilled'=>'Terpenuhi','rejected'=>'Ditolak','cancelled'=>'Dibatalkan'];
$pageTitle='Knowledge Requests'; include 'kms_layout_top.php';
?>
<div class="page-headline"><div><div class="eyebrow">KNOWLEDGE GAP</div><h1>Knowledge Requests</h1><p>Ajukan informasi yang belum tersedia atau perlu diperjelas.</p></div></div>
<?php if($msg):?><div class="alert alert-success"><?=e($msg)?></div><?php endif;?><?php if($err):?><div class="alert alert-error"><?=e($err)?></div><?php endif;?>
<div class="request-layout"><section class="card"><h2>New Request</h2><p class="muted">Contoh: “Bagaimana prosedur menangani retur?”</p><form method="POST"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><div class="form-group"><label>Title</label><input name="title" required></div><div class="form-group"><label>Question / details</label><textarea name="description" rows="7" required></textarea></div><div class="form-row"><div class="form-group"><label>Category</label><select name="category_id"><option value="0">Uncategorized</option><?php foreach($cats as $c):?><option value="<?=$c['id']?>"><?=e($c['name'])?></option><?php endforeach;?></select></div><div class="form-group"><label>Priority</label><select name="priority"><option>low</option><option selected>medium</option><option>high</option><option>urgent</option></select></div></div><?php if(user_has_any_role(['manager','admin'])):?><div class="form-group"><label>Assign to employee</label><select name="assigned_to_user_id"><option value="0">Unassigned</option><?php foreach($employees as $emp):?><option value="<?=$emp['id']?>"><?=e($emp['name'])?> · <?=e($emp['roles'])?></option><?php endforeach;?></select></div><?php endif;?><button class="btn btn-primary">Submit Request</button></form></section><div><?php if($assigned):?><section class="card" style="margin-bottom:16px"><div class="section-header"><div><h2>Ditugaskan kepada saya</h2><p class="muted">Tulis artikel jawaban; permintaan terpenuhi otomatis saat artikel terbit.</p></div></div><?php foreach($assigned as $r):?><div class="request-row" style="flex-wrap:wrap"><div><strong><?=e($r['title'])?></strong><span><?=e($r['priority'])?> · dari <?=e($unames[(int)$r['requester_user_id']]??'-')?></span><span><?=e($r['description'])?></span></div><span class="status-pill status-<?=e($r['status'])?>"><?=e($stLabel[$r['status']])?></span><div class="action-row"><a class="btn btn-primary btn-sm" href="knowledge_create.php?request=<?=(int)$r['id']?>">Tulis artikel</a><?php if($r['status']==='open'):?><form method="POST"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="request_id" value="<?=(int)$r['id']?>"><button class="btn btn-ghost btn-sm" name="action" value="start">Mulai kerjakan</button></form><?php endif;?></div></div><?php endforeach;?></section><?php endif;?><section class="card"><div class="section-header"><div><h2>My Requests</h2><p class="muted">Riwayat request yang kamu buat.</p></div></div><?php foreach($mine as $r):?><div class="request-row" style="flex-wrap:wrap"><div><strong><?=e($r['title'])?></strong><span><?=e($r['category_name']?:'Uncategorized')?> · <?=e($r['priority'])?><?php if($r['assigned_to_user_id']):?> · Penjawab: <?=e($unames[(int)$r['assigned_to_user_id']]??'-')?><?php endif;?></span>
<?php if($r['resolved_knowledge_id']&&$r['kn_status']==='published'):?><span>Jawaban: <a href="knowledge_view.php?id=<?=(int)$r['resolved_knowledge_id']?>"><?=e($r['kn_title'])?></a></span><?php endif;?>
<?php if($r['status']==='rejected'&&$r['resolution_note']):?><span>Alasan: <?=e($r['resolution_note'])?></span><?php endif;?></div>
<span class="status-pill status-<?=e($r['status'])?>"><?=e($stLabel[$r['status']]??$r['status'])?></span>
<?php if(in_array($r['status'],['open','in_progress'],true)):?><form method="POST"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="request_id" value="<?=(int)$r['id']?>"><button class="btn btn-ghost btn-sm" name="action" value="cancel" onclick="return confirm('Batalkan request ini?')">Batalkan</button></form><?php endif;?></div><?php endforeach;?><?php if(!$mine):?><div class="empty-state">Belum ada request.</div><?php endif;?></section></div></div>
<?php include 'kms_layout_bottom.php'; ?>
