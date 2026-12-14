<a class="back-link" href="<?= e(url('reports')) ?>">← Retour aux interventions</a><div class="page-heading"><div><div class="eyebrow"><?= e(report_ref($report['id'])) ?> <?= $report['archived'] ? '· ARCHIVÉE' : '' ?></div><h1 class="detail-title"><?= e($report['title']) ?></h1><p><?= icon('pin') ?> <?= e($report['location']) ?></p></div><?php if (($demo || can_edit($user, $report)) && !$report['archived']): ?><a class="button primary" href="<?= e(url('edit', ['id'=>$report['id']])) ?>"><?= icon('tool') ?> Modifier</a><?php endif ?></div>
<div class="detail-layout"><section class="panel"><div class="panel-heading"><h2>Compte rendu technique</h2><?= badge($report['status']) ?></div><dl class="detail-fields"><div><dt>Installation</dt><dd><?= icon(category_icon($report['category'])) ?> <?= e($report['category']) ?></dd></div><div><dt>Priorité</dt><dd><?= badge($report['priority']) ?></dd></div><div><dt>État de l’équipement</dt><dd><?= badge($report['condition']) ?></dd></div><div><dt>Pièce à remplacer</dt><dd><?= e($report['part'] ?: 'Non renseignée') ?></dd></div><div class="full"><dt>Observations</dt><dd class="preserve-lines"><?= e($report['notes'] ?: 'Aucune observation pour le moment.') ?></dd></div></dl></section><aside class="panel metadata"><h2>Suivi de l’intervention</h2><dl><dt>Créée par</dt><dd><?= e($report['owner_name']) ?></dd><dt>Date du signalement (UTC)</dt><dd><?= date_fr($report['created_at'], true) ?></dd><dt>Dernière mise à jour (UTC)</dt><dd><?= date_fr($report['updated_at'], true) ?></dd><dt>Version du rapport</dt><dd><?= (int)$report['version'] ?></dd></dl><a class="text-link" href="<?= e(url('history')) ?>"><?= icon('history') ?> Consulter le journal</a></aside></div>

<?php
$canAttach = !$demo && $report && can_edit($user, $report) && !$report['archived'];
if (!$demo): ?>
<section class="panel attachments-panel">
<div class="panel-heading"><div><h2>Pièces jointes <span class="count-pill"><?= count($attachments) ?></span></h2><p>Photos du constat ou document PDF. Formats JPEG, PNG et PDF, 5 Mo maximum.</p></div></div>
<?php if (!empty($attachmentErrors)): ?><div class="notice error" role="alert"><div><strong>Certains fichiers ont été refusés.</strong><ul><?php foreach ($attachmentErrors as $message): ?><li><?= e($message) ?></li><?php endforeach ?></ul></div></div><?php endif ?>
<?php if ($attachments): ?>
<ul class="attachment-grid">
<?php foreach ($attachments as $file): ?>
<li class="attachment-card">
<?php if ($file['mime_type'] === 'image/jpeg' || $file['mime_type'] === 'image/png'): ?>
<a class="attachment-thumb" href="<?= e(url('attachment', ['id'=>$file['id']])) ?>" target="_blank" rel="noopener"><img src="<?= e(url('attachment', ['id'=>$file['id']])) ?>" alt="Aperçu de <?= e($file['original_name']) ?>" loading="lazy"></a>
<?php else: ?>
<a class="attachment-thumb pdf" href="<?= e(url('attachment', ['id'=>$file['id']])) ?>"><?= icon('file') ?><span>PDF</span></a>
<?php endif ?>
<div class="attachment-meta"><strong title="<?= e($file['original_name']) ?>"><?= e(mb_substr($file['original_name'], 0, 32)) ?></strong><span><?= e(attachment_human_size((int) $file['size'])) ?> · <?= e(date_fr($file['created_at'])) ?></span></div>
<div class="attachment-actions"><a class="text-link" href="<?= e(url('attachment', ['id'=>$file['id']])) ?>">Ouvrir</a>
<?php if ($canAttach): ?><form method="post" action="<?= e(url('report', ['id'=>$report['id']])) ?>" data-confirm="Supprimer définitivement cette pièce jointe ?"><?= csrf_field() ?><input type="hidden" name="action" value="detach"><input type="hidden" name="attachment" value="<?= (int) $file['id'] ?>"><button class="link-danger" type="submit">Supprimer</button></form><?php endif ?></div>
</li>
<?php endforeach ?>
</ul>
<?php else: ?>
<div class="empty-state compact"><p>Aucune pièce jointe pour le moment.</p></div>
<?php endif ?>
<?php if ($canAttach && count($attachments) < ATTACHMENT_MAX_PER_REPORT): ?>
<form class="upload-form" method="post" action="<?= e(url('report', ['id'=>$report['id']])) ?>" enctype="multipart/form-data">
<?= csrf_field() ?><input type="hidden" name="action" value="attach">
<label class="upload-drop" for="attachments"><span class="aside-icon"><?= icon('plus') ?></span><strong>Ajouter des fichiers</strong><span>JPEG, PNG ou PDF · 5 Mo par fichier · <?= ATTACHMENT_MAX_PER_REPORT ?> au total</span></label>
<input id="attachments" name="attachments[]" type="file" accept="image/jpeg,image/png,application/pdf" multiple>
<button class="button secondary" type="submit">Téléverser</button>
</form>
<?php elseif ($canAttach): ?><p class="muted">Maximum de <?= ATTACHMENT_MAX_PER_REPORT ?> pièces jointes atteint.</p><?php endif ?>
</section>
<?php endif ?>
<?php if (!$demo && $user['role']==='admin' && !$report['archived']): ?><section class="panel archive-panel"><div><h3>Archiver cette intervention</h3><p>Le rapport quitte la liste active, mais reste conservé dans l’historique.</p></div><form method="post" action="<?= e(url('report', ['id'=>$report['id']])) ?>" data-confirm="Archiver cette intervention ? Elle restera consultable dans l’historique."><?= csrf_field() ?><input type="hidden" name="action" value="archive"><input type="hidden" name="version" value="<?= (int)$report['version'] ?>"><button class="button danger" type="submit">Archiver le rapport</button></form></section><?php endif ?>
