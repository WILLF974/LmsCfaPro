<?php
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/layout.php';
requireLogin();
if (!isStudent()) redirect(getDashboardUrl());

$pdo    = getDB();
$userId = (int)$_SESSION['user_id'];

// Accès individuels
$grantsStmt = $pdo->prepare("SELECT *, NULL AS cohort_name FROM access_grants WHERE user_id = ? AND revoked_at IS NULL ORDER BY granted_at DESC");
$grantsStmt->execute([$userId]);
$grants = $grantsStmt->fetchAll();

// Accès via cohortes
try {
    $cgStmt = $pdo->prepare("
        SELECT cag.id, cag.scope_type, cag.scope_id, cag.granted_at, cag.notes,
               co.name AS cohort_name
        FROM cohort_access_grants cag
        JOIN cohorts co ON cag.cohort_id = co.id
        JOIN cohort_members cm ON cm.cohort_id = cag.cohort_id
        WHERE cm.student_id = ? AND cag.revoked_at IS NULL
        ORDER BY cag.granted_at DESC
    ");
    $cgStmt->execute([$userId]);
    $seenScopes = [];
    foreach ($grants as $g) { $seenScopes[$g['scope_type'].':'.$g['scope_id']] = true; }
    foreach ($cgStmt->fetchAll() as $cg) {
        $key = $cg['scope_type'].':'.$cg['scope_id'];
        if (!isset($seenScopes[$key])) { $grants[] = $cg; $seenScopes[$key] = true; }
    }
} catch (\Exception $e) {}

$labelDefs = [
    'rncp_title'    => ['icon'=>'fa-certificate', 'color'=>'#8b5cf6', 'label'=>'Titre RNCP',    'sql'=>"SELECT CONCAT(rncp_code,' — ',title) FROM rncp_titles WHERE id=?"],
    'activity_type' => ['icon'=>'fa-layer-group', 'color'=>'#f59e0b', 'label'=>'Activité type', 'sql'=>"SELECT CONCAT(code,' — ',title) FROM activity_types WHERE id=?"],
    'competency'    => ['icon'=>'fa-bullseye',    'color'=>'#ef4444', 'label'=>'Compétence',    'sql'=>"SELECT CONCAT(code,' — ',title) FROM competencies WHERE id=?"],
    'sequence'      => ['icon'=>'fa-list-ol',     'color'=>'#10b981', 'label'=>'Séquence',      'sql'=>"SELECT title FROM sequences WHERE id=?"],
    'module'        => ['icon'=>'fa-bookmark',    'color'=>'#0ea5e9', 'label'=>'Séance',        'sql'=>"SELECT title FROM modules WHERE id=?"],
];
$moduleWhere = [
    'module'        => 'm.id = ?',
    'sequence'      => 'm.sequence_id = ?',
    'competency'    => 'seq.competency_id = ?',
    'activity_type' => 'c.activity_type_id = ?',
    'rncp_title'    => 'at.rncp_title_id = ?',
];

$items = [];
foreach ($grants as $g) {
    $def  = $labelDefs[$g['scope_type']];
    $s    = $pdo->prepare($def['sql']); $s->execute([(int)$g['scope_id']]);
    $scopeLabel = $s->fetchColumn() ?: '(supprimé)';

    $modsStmt = $pdo->prepare("
        SELECT m.id, m.title, m.content_type, m.xp_reward, m.duration_hours,
               mp.status AS progress_status,
               seq.id AS seq_id, seq.title AS seq_title, seq.order_num AS seq_order,
               c.id AS comp_id, c.code AS comp_code, c.title AS comp_title,
               at.id AS at_id, at.code AS at_code, at.title AS at_title,
               rt.id AS rncp_id, rt.rncp_code, rt.title AS rncp_title
        FROM modules m
        LEFT JOIN sequences seq ON m.sequence_id = seq.id
        LEFT JOIN competencies c ON seq.competency_id = c.id
        LEFT JOIN activity_types at ON c.activity_type_id = at.id
        LEFT JOIN rncp_titles rt ON at.rncp_title_id = rt.id
        LEFT JOIN module_progress mp ON mp.module_id = m.id AND mp.user_id = ?
        WHERE {$moduleWhere[$g['scope_type']]}
          AND (m.is_published IS NULL OR m.is_published = 1)
          AND (seq.is_published IS NULL OR seq.is_published = 1)
        ORDER BY rt.rncp_code, at.code, c.code, seq.order_num, m.order_num
    ");
    $modsStmt->execute([$userId, (int)$g['scope_id']]);
    $modules = $modsStmt->fetchAll();

    $tree = [];

    if (in_array($g['scope_type'], ['rncp_title', 'activity_type', 'competency', 'sequence'])) {
        $seqWhereMap = [
            'sequence'      => 'seq.id = ?',
            'competency'    => 'seq.competency_id = ?',
            'activity_type' => 'c.activity_type_id = ?',
            'rncp_title'    => 'at.rncp_title_id = ?',
        ];
        $seqsStmt = $pdo->prepare("
            SELECT seq.id AS seq_id, seq.title AS seq_title, seq.order_num AS seq_order,
                   c.id AS comp_id, c.code AS comp_code, c.title AS comp_title,
                   at.id AS at_id, at.code AS at_code, at.title AS at_title,
                   rt.id AS rncp_id, rt.rncp_code, rt.title AS rncp_title
            FROM sequences seq
            LEFT JOIN competencies c ON seq.competency_id = c.id
            LEFT JOIN activity_types at ON c.activity_type_id = at.id
            LEFT JOIN rncp_titles rt ON at.rncp_title_id = rt.id
            WHERE {$seqWhereMap[$g['scope_type']]}
              AND (seq.is_published IS NULL OR seq.is_published = 1)
            ORDER BY rt.rncp_code, at.code, c.code, seq.order_num
        ");
        $seqsStmt->execute([(int)$g['scope_id']]);
        foreach ($seqsStmt->fetchAll() as $seq) {
            $ak = $seq['at_code'] ?: '__none';
            $ck = $seq['comp_code'] ?: '__none';
            $sk = (string)$seq['seq_id'];
            if (!isset($tree[$ak])) $tree[$ak] = [
                'id'=>$seq['at_id'], 'code'=>$seq['at_code'], 'title'=>$seq['at_title'],
                'rncp_id'=>$seq['rncp_id'], 'rncp_code'=>$seq['rncp_code'], 'rncp_title'=>$seq['rncp_title'],
                'comps'=>[]
            ];
            if (!isset($tree[$ak]['comps'][$ck])) $tree[$ak]['comps'][$ck] = [
                'id'=>$seq['comp_id'], 'code'=>$seq['comp_code'], 'title'=>$seq['comp_title'], 'seqs'=>[]
            ];
            if (!isset($tree[$ak]['comps'][$ck]['seqs'][$sk])) $tree[$ak]['comps'][$ck]['seqs'][$sk] = [
                'id'=>$seq['seq_id'], 'title'=>$seq['seq_title'], 'modules'=>[]
            ];
        }
    }

    foreach ($modules as $m) {
        $ak = $m['at_code'] ?: '__none';
        $ck = $m['comp_code'] ?: '__none';
        $sk = $m['seq_id'] !== null ? (string)$m['seq_id'] : '__none';
        if (!isset($tree[$ak])) $tree[$ak] = [
            'id'=>$m['at_id'], 'code'=>$m['at_code'], 'title'=>$m['at_title'],
            'rncp_id'=>$m['rncp_id'], 'rncp_code'=>$m['rncp_code'], 'rncp_title'=>$m['rncp_title'],
            'comps'=>[]
        ];
        if (!isset($tree[$ak]['comps'][$ck])) $tree[$ak]['comps'][$ck] = [
            'id'=>$m['comp_id'], 'code'=>$m['comp_code'], 'title'=>$m['comp_title'], 'seqs'=>[]
        ];
        if (!isset($tree[$ak]['comps'][$ck]['seqs'][$sk])) $tree[$ak]['comps'][$ck]['seqs'][$sk] = [
            'id'=>$m['seq_id'], 'title'=>$m['seq_title'], 'modules'=>[]
        ];
        $tree[$ak]['comps'][$ck]['seqs'][$sk]['modules'][] = $m;
    }

    $items[] = [
        'scopeType'  => $g['scope_type'],
        'scopeLabel' => $scopeLabel,
        'icon'       => $def['icon'],
        'color'      => $def['color'],
        'levelLabel' => $def['label'],
        'cohortName' => $g['cohort_name'] ?? null,
        'tree'       => $tree,
        'total'      => count($modules),
        'done'       => count(array_filter($modules, fn($m) => $m['progress_status'] === 'completed')),
    ];
}

// ── Collecte des options de filtre (tous accès confondus) ─────────────────────
$filterRncp = []; $filterAt = []; $filterComp = []; $filterSeq = []; $filterMod = [];
foreach ($items as $item) {
    foreach ($item['tree'] as $at) {
        if ($at['rncp_id']) $filterRncp[$at['rncp_id']] = ['code'=>$at['rncp_code'], 'title'=>$at['rncp_title']];
        if ($at['id'])      $filterAt[$at['id']]   = ['code'=>$at['code'],  'title'=>$at['title'],  'rncp'=>$at['rncp_id']];
        foreach ($at['comps'] as $comp) {
            if ($comp['id']) $filterComp[$comp['id']] = ['code'=>$comp['code'], 'title'=>$comp['title'], 'at'=>$at['id']];
            foreach ($comp['seqs'] as $seq) {
                if ($seq['id']) $filterSeq[$seq['id']] = ['title'=>$seq['title'], 'comp'=>$comp['id']];
                foreach ($seq['modules'] as $m) {
                    $filterMod[$m['id']] = ['title'=>$m['title'], 'seq'=>$seq['id']];
                }
            }
        }
    }
}
ksort($filterRncp); ksort($filterAt); ksort($filterComp); ksort($filterSeq); ksort($filterMod);

renderHead('Accès complémentaires');
renderSidebar('student');
renderTopbar('Accès complémentaires', [['Mon espace', url('student/index.php')], ['Accès complémentaires', '']]);
?>
<div class="page-content fade-in">
  <?= renderFlash() ?>

  <div style="background:rgba(139,92,246,.07);border:1px solid rgba(139,92,246,.25);border-radius:var(--radius-lg);padding:14px 18px;margin-bottom:20px;font-size:13px;color:var(--text-secondary)">
    <i class="fas fa-info-circle" style="color:#8b5cf6;margin-right:6px"></i>
    Ressources auxquelles vous avez accès en dehors de vos formations inscrites.
  </div>

  <?php if (empty($items)): ?>
  <div class="empty-state">
    <div class="icon">🔓</div>
    <h3>Aucun accès complémentaire</h3>
    <p>Vous n'avez pas d'accès indépendant attribué pour le moment.</p>
  </div>
  <?php else: ?>

  <!-- ── Barre de filtres cascade ────────────────────────────────────────────── -->
  <div style="background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius-lg);padding:14px 16px;margin-bottom:18px">
    <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--text-muted);margin-bottom:10px">
      <i class="fas fa-filter" style="margin-right:5px"></i>Filtrer par
    </div>
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
      <select id="af-rncp" style="flex:1;min-width:140px;max-width:200px;font-size:12px;padding:5px 8px;border-radius:var(--radius);border:1px solid var(--border);background:var(--bg-elevated);color:var(--text)">
        <option value="">Tous les RNCP</option>
        <?php foreach ($filterRncp as $rId => $r): ?>
        <option value="<?= $rId ?>"><?= e($r['code'] . ' — ' . mb_substr($r['title'], 0, 30)) ?></option>
        <?php endforeach; ?>
      </select>

      <i class="fas fa-chevron-right" style="color:var(--text-faint);font-size:10px;flex-shrink:0"></i>

      <select id="af-at" style="flex:1;min-width:140px;max-width:200px;font-size:12px;padding:5px 8px;border-radius:var(--radius);border:1px solid var(--border);background:var(--bg-elevated);color:var(--text)">
        <option value="">Toutes les AT</option>
        <?php foreach ($filterAt as $aId => $a): ?>
        <option value="<?= $aId ?>" data-rncp="<?= (int)$a['rncp'] ?>"><?= e($a['code'] . ' — ' . mb_substr($a['title'], 0, 28)) ?></option>
        <?php endforeach; ?>
      </select>

      <i class="fas fa-chevron-right" style="color:var(--text-faint);font-size:10px;flex-shrink:0"></i>

      <select id="af-comp" style="flex:1;min-width:140px;max-width:200px;font-size:12px;padding:5px 8px;border-radius:var(--radius);border:1px solid var(--border);background:var(--bg-elevated);color:var(--text)">
        <option value="">Toutes les compétences</option>
        <?php foreach ($filterComp as $cId => $c): ?>
        <option value="<?= $cId ?>" data-at="<?= (int)$c['at'] ?>"><?= e($c['code'] . ' — ' . mb_substr($c['title'], 0, 28)) ?></option>
        <?php endforeach; ?>
      </select>

      <i class="fas fa-chevron-right" style="color:var(--text-faint);font-size:10px;flex-shrink:0"></i>

      <select id="af-seq" style="flex:1;min-width:140px;max-width:200px;font-size:12px;padding:5px 8px;border-radius:var(--radius);border:1px solid var(--border);background:var(--bg-elevated);color:var(--text)">
        <option value="">Toutes les séquences</option>
        <?php foreach ($filterSeq as $sId => $s): ?>
        <option value="<?= $sId ?>" data-comp="<?= (int)$s['comp'] ?>"><?= e(mb_substr($s['title'], 0, 35)) ?></option>
        <?php endforeach; ?>
      </select>

      <i class="fas fa-chevron-right" style="color:var(--text-faint);font-size:10px;flex-shrink:0"></i>

      <select id="af-mod" style="flex:1;min-width:140px;max-width:200px;font-size:12px;padding:5px 8px;border-radius:var(--radius);border:1px solid var(--border);background:var(--bg-elevated);color:var(--text)">
        <option value="">Toutes les séances</option>
        <?php foreach ($filterMod as $mId => $mo): ?>
        <option value="<?= $mId ?>" data-seq="<?= (int)$mo['seq'] ?>"><?= e(mb_substr($mo['title'], 0, 35)) ?></option>
        <?php endforeach; ?>
      </select>

      <button id="af-reset" onclick="accessFilterReset()" style="padding:5px 12px;font-size:12px;border-radius:var(--radius);border:1px solid var(--border);background:var(--bg-elevated);color:var(--text-muted);cursor:pointer;flex-shrink:0">
        <i class="fas fa-times" style="margin-right:4px"></i>Réinitialiser
      </button>
      <button id="af-fold" onclick="accessFoldToggle()" style="padding:5px 12px;font-size:12px;border-radius:var(--radius);border:1px solid var(--border);background:var(--bg-elevated);color:var(--text-muted);cursor:pointer;flex-shrink:0">
        <i class="fas fa-compress-alt" style="margin-right:4px"></i>Tout replier
      </button>
    </div>
    <div id="af-count" style="font-size:11px;color:var(--text-muted);margin-top:8px;display:none"></div>
  </div>

  <div id="access-items" style="display:flex;flex-direction:column;gap:16px">

  <?php foreach ($items as $gIdx => $item):
    $gId       = 'g'.$gIdx;
    $scopeType = $item['scopeType'];
    $showAt    = $scopeType === 'rncp_title';
    $showComp  = in_array($scopeType, ['rncp_title','activity_type']);
    $showSeq   = in_array($scopeType, ['rncp_title','activity_type','competency']);
  ?>
  <div class="card access-grant-card" style="border:1px solid <?= $item['color'] ?>33">

    <!-- En-tête -->
    <div style="padding:13px 18px;background:<?= $item['color'] ?>0f;border-bottom:1px solid <?= $item['color'] ?>22;display:flex;align-items:center;gap:12px">
      <i class="fas <?= $item['icon'] ?>" style="color:<?= $item['color'] ?>;font-size:17px;flex-shrink:0"></i>
      <div style="flex:1;min-width:0">
        <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:<?= $item['color'] ?>;margin-bottom:2px"><?= $item['levelLabel'] ?></div>
        <div style="font-size:14px;font-weight:700;color:white;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($item['scopeLabel']) ?></div>
        <?php if ($item['cohortName']): ?>
        <div style="font-size:10px;color:var(--text-muted);margin-top:2px"><i class="fas fa-users" style="font-size:9px;margin-right:3px"></i>Via cohorte : <?= e($item['cohortName']) ?></div>
        <?php endif; ?>
      </div>
      <?php if ($scopeType !== 'module' && $item['total'] > 0): ?>
      <div style="font-size:12px;font-weight:700;color:<?= $item['done']===$item['total'] ? 'var(--success)' : 'var(--text-muted)' ?>;white-space:nowrap"><?= $item['done'] ?>/<?= $item['total'] ?> validées</div>
      <?php endif; ?>
    </div>

    <?php if ($scopeType === 'module'): ?>
    <?php
      $m = null;
      foreach ($item['tree'] as $at) { foreach ($at['comps'] as $comp) { foreach ($comp['seqs'] as $seq) { foreach ($seq['modules'] as $_m) { $m = $_m; break 4; } } } }
      if ($m):
        $isDone = $m['progress_status']==='completed'; $isStarted = $m['progress_status']==='in_progress';
    ?>
    <div class="af-module-row" data-mod-id="<?= $m['id'] ?>" data-seq-id="<?= (int)($m['seq_id']??0) ?>" data-comp-id="0" data-at-id="0" data-rncp-id="0"
         style="padding:14px 18px;display:flex;align-items:center;gap:12px">
      <div style="width:32px;height:32px;border-radius:50%;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-size:13px;<?= $isDone ? 'background:rgba(16,185,129,.2);color:var(--success)' : ($isStarted ? 'background:rgba(99,102,241,.2);color:var(--primary-light)' : 'background:var(--bg-elevated);color:var(--text-muted)') ?>">
        <?php if ($isDone): ?><i class="fas fa-check"></i><?php elseif ($isStarted): ?><i class="fas fa-play"></i><?php else: ?><i class="<?= getContentTypeIcon($m['content_type']) ?>"></i><?php endif; ?>
      </div>
      <div style="flex:1">
        <div style="font-size:13px;font-weight:600"><?= e($m['title']) ?></div>
        <div style="font-size:11px;color:var(--text-muted);margin-top:2px">
          <i class="<?= getContentTypeIcon($m['content_type']) ?>"></i> <?= ucfirst($m['content_type']) ?>
          <?php if ($m['xp_reward']): ?>&nbsp;<span style="color:var(--warning)"><i class="fas fa-bolt"></i> +<?= $m['xp_reward'] ?> XP</span><?php endif; ?>
        </div>
      </div>
      <a href="<?= url('student/course/seance.php?id='.$m['id']) ?>" class="btn <?= $isDone ? 'btn-ghost' : 'btn-primary' ?> btn-sm">
        <i class="fas fa-<?= $isDone ? 'eye' : 'play' ?>"></i> <?= $isDone ? 'Revoir' : ($isStarted ? 'Continuer' : 'Ouvrir') ?>
      </a>
    </div>
    <?php endif; ?>

    <?php elseif (empty($item['tree'])): ?>
    <div style="padding:14px 16px;font-size:12px;color:var(--text-muted);font-style:italic">
      <i class="fas fa-info-circle" style="margin-right:5px"></i> Aucune séquence ni séance disponible dans ce périmètre pour le moment.
    </div>
    <?php else: ?>
    <div class="af-tree" style="padding:8px 10px 10px">

    <?php $atIdx = 0; $seqNum = 0; foreach ($item['tree'] as $atKey => $at): $atIdx++;
      $atNodeId = $gId.'-at-'.$atIdx;
      $atTotal = $atDone = 0;
      foreach ($at['comps'] as $comp) { foreach ($comp['seqs'] as $seq) { foreach ($seq['modules'] as $m) { $atTotal++; if ($m['progress_status']==='completed') $atDone++; }}}
      $atPct = $atTotal > 0 ? round($atDone/$atTotal*100) : 0;
      $atComplete = $atTotal > 0 && $atPct === 100;
    ?>

    <div class="af-at-node" data-at-id="<?= (int)$at['id'] ?>" data-rncp-id="<?= (int)($at['rncp_id']??0) ?>">
    <?php if ($showAt && $at['code']): ?>
    <div style="margin-bottom:8px;border-radius:var(--radius);border:1px solid <?= $atComplete ? 'rgba(16,185,129,.2)' : 'rgba(245,158,11,.18)' ?>;overflow:hidden">
      <div onclick="treeToggle('<?= $atNodeId ?>')" style="padding:10px 13px;cursor:pointer;user-select:none;display:flex;align-items:center;gap:10px;background:<?= $atComplete ? 'rgba(16,185,129,.05)' : 'rgba(245,158,11,.04)' ?>">
        <span style="font-size:9px;font-weight:800;padding:2px 7px;border-radius:3px;background:rgba(245,158,11,.15);color:#f59e0b;flex-shrink:0"><?= e($at['code']) ?></span>
        <div style="flex:1;min-width:0"><div style="font-weight:700;font-size:13px;color:white;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($at['title'] ?: 'Activités non classées') ?></div></div>
        <div style="font-size:11px;color:<?= $atComplete ? 'var(--success)' : '#f59e0b' ?>"><?= $atPct ?>%</div>
        <i class="fas fa-chevron-down" id="chev-<?= $atNodeId ?>" style="color:var(--text-muted);transition:.25s"></i>
      </div>
      <div id="<?= $atNodeId ?>" style="display:block;padding:5px 7px 7px">
    <?php else: ?>
    <div><div>
    <?php endif; ?>

      <?php $compIdx = 0; foreach ($at['comps'] as $compKey => $comp): $compIdx++;
        $compNodeId = $gId.'-at-'.$atIdx.'-c-'.$compIdx;
        $compTotal = $compDone = 0;
        foreach ($comp['seqs'] as $seq) { foreach ($seq['modules'] as $m) { $compTotal++; if ($m['progress_status']==='completed') $compDone++; }}
        $compPct = $compTotal > 0 ? round($compDone/$compTotal*100) : 0;
        $compComplete = $compTotal > 0 && $compPct === 100;
      ?>

      <div class="af-comp-node" data-comp-id="<?= (int)$comp['id'] ?>" data-at-id="<?= (int)$at['id'] ?>">
      <?php if ($showComp && $comp['code']): ?>
      <div style="margin-bottom:6px;border-radius:calc(var(--radius)-1px);border:1px solid <?= $compComplete ? 'rgba(16,185,129,.2)' : 'rgba(99,102,241,.18)' ?>;overflow:hidden">
        <div onclick="treeToggle('<?= $compNodeId ?>')" style="padding:8px 11px;cursor:pointer;user-select:none;display:flex;align-items:center;gap:9px;background:<?= $compComplete ? 'rgba(16,185,129,.05)' : 'rgba(99,102,241,.06)' ?>">
          <span style="font-size:9px;font-weight:800;padding:2px 6px;border-radius:3px;background:rgba(99,102,241,.2);color:var(--primary-light);flex-shrink:0"><?= e($comp['code']) ?></span>
          <div style="flex:1;min-width:0"><div style="font-weight:600;font-size:12px;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($comp['title'] ?: 'Compétence') ?></div></div>
          <div style="font-size:11px;color:<?= $compComplete ? 'var(--success)' : 'var(--primary-light)' ?>"><?= $compPct ?>% <span style="color:var(--text-faint)">(<?= $compDone ?>/<?= $compTotal ?>)</span></div>
          <i class="fas fa-chevron-down" id="chev-<?= $compNodeId ?>" style="color:var(--text-muted);transition:.25s"></i>
        </div>
        <div id="<?= $compNodeId ?>" style="display:block;padding:4px 6px 6px">
      <?php else: ?>
      <div><div>
      <?php endif; ?>

        <?php foreach ($comp['seqs'] as $sk => $seq): $seqNum++;
          $seqNodeId  = $gId.'-s-'.$seqNum;
          $seqTotal   = count($seq['modules']);
          $seqDone    = count(array_filter($seq['modules'], fn($m) => $m['progress_status']==='completed'));
          $seqComplete = $seqTotal > 0 && $seqDone === $seqTotal;
        ?>
        <div class="af-seq-node" data-seq-id="<?= (int)($seq['id']??0) ?>" data-comp-id="<?= (int)$comp['id'] ?>"
             style="margin-bottom:4px;border-radius:calc(var(--radius)-2px);border:1px solid <?= $seqComplete ? 'rgba(16,185,129,.12)' : 'rgba(255,255,255,.05)' ?>;overflow:hidden">
          <?php if ($showSeq && $seq['id']): ?>
          <div onclick="treeToggle('<?= $seqNodeId ?>')" style="padding:7px 10px;cursor:pointer;user-select:none;display:flex;align-items:center;gap:8px;background:<?= $seqComplete ? 'rgba(16,185,129,.04)' : 'var(--bg-elevated)' ?>">
            <div style="width:20px;height:20px;border-radius:50%;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-size:9px;font-weight:800;color:white;background:<?= $seqComplete ? 'var(--success)' : 'rgba(99,102,241,.4)' ?>"><?= $seqComplete ? '<i class="fas fa-check" style="font-size:8px"></i>' : $seqNum ?></div>
            <div style="flex:1;min-width:0"><div style="font-size:12px;font-weight:600;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($seq['title'] ?: 'Séquence') ?></div></div>
            <div style="font-size:10px;color:<?= $seqComplete ? 'var(--success)' : 'var(--text-muted)' ?>"><?= $seqDone ?>/<?= $seqTotal ?></div>
            <i class="fas fa-chevron-down" id="chev-<?= $seqNodeId ?>" style="color:var(--text-muted);transition:.25s;transform:rotate(-90deg)"></i>
          </div>
          <div id="<?= $seqNodeId ?>" style="display:none">
          <?php endif; ?>

          <?php foreach ($seq['modules'] as $m):
            $isDone = $m['progress_status']==='completed'; $isStarted = $m['progress_status']==='in_progress';
          ?>
          <div class="af-module-row" data-mod-id="<?= $m['id'] ?>" data-seq-id="<?= (int)($m['seq_id']??0) ?>" data-comp-id="<?= (int)$comp['id'] ?>" data-at-id="<?= (int)$at['id'] ?>" data-rncp-id="<?= (int)($at['rncp_id']??0) ?>"
               style="display:flex;align-items:center;gap:10px;padding:8px 10px 8px 20px;border-top:1px solid var(--border-faint,rgba(255,255,255,.04));<?= $isDone ? 'background:rgba(16,185,129,.03)' : ($isStarted ? 'background:rgba(99,102,241,.03)' : '') ?>">
            <div style="width:20px;height:20px;border-radius:50%;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-size:9px;<?= $isDone ? 'background:rgba(16,185,129,.2);color:var(--success)' : ($isStarted ? 'background:rgba(99,102,241,.2);color:var(--primary-light)' : 'background:var(--bg-elevated);color:var(--text-muted)') ?>">
              <?php if ($isDone): ?><i class="fas fa-check"></i><?php elseif ($isStarted): ?><i class="fas fa-play" style="font-size:8px;margin-left:1px"></i><?php else: ?><i class="<?= getContentTypeIcon($m['content_type']) ?>" style="font-size:8px"></i><?php endif; ?>
            </div>
            <div style="flex:1;min-width:0">
              <a href="<?= url('student/course/seance.php?id='.$m['id']) ?>" style="display:block;font-size:12px;font-weight:<?= $isDone ? '400' : '600' ?>;color:<?= $isDone ? 'var(--text-muted)' : 'var(--text)' ?>;text-decoration:none;margin-bottom:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($m['title']) ?></a>
              <div style="display:flex;gap:8px;font-size:10px;color:var(--text-faint)">
                <span><i class="<?= getContentTypeIcon($m['content_type']) ?>"></i> <?= ucfirst($m['content_type']) ?></span>
                <?php if ($m['duration_hours']): ?><span><i class="fas fa-clock"></i> <?= $m['duration_hours'] ?>h</span><?php endif; ?>
                <?php if ($m['xp_reward']): ?><span style="color:var(--warning)"><i class="fas fa-bolt"></i> +<?= $m['xp_reward'] ?> XP</span><?php endif; ?>
              </div>
            </div>
            <a href="<?= url('student/course/seance.php?id='.$m['id']) ?>" class="btn <?= $isDone ? 'btn-ghost' : ($isStarted ? 'btn-primary' : 'btn-ghost') ?> btn-sm" style="padding:3px 7px;flex-shrink:0">
              <i class="fas fa-<?= $isDone ? 'eye' : ($isStarted ? 'play' : 'arrow-right') ?>" style="font-size:10px"></i>
            </a>
          </div>
          <?php endforeach; ?>

          <?php if (empty($seq['modules'])): ?>
          <div style="padding:8px 12px;font-size:11px;color:var(--text-muted);font-style:italic">
            <i class="fas fa-info-circle" style="margin-right:4px"></i> Aucune séance dans cette séquence.
          </div>
          <?php endif; ?>

          <?php if ($showSeq && $seq['id']): ?></div><?php endif; ?>
        </div><!-- fin seq-node -->
        <?php endforeach; ?>

      </div></div><!-- fin comp-node intérieur -->
      </div><!-- fin af-comp-node -->
      <?php endforeach; ?>

    </div></div><!-- fin at-node intérieur -->
    </div><!-- fin af-at-node -->
    <?php endforeach; ?>

    </div><!-- fin af-tree -->
    <?php endif; ?>

  </div><!-- fin card -->
  <?php endforeach; ?>

  </div><!-- fin access-items -->
  <?php endif; ?>
</div>

<script>
function treeToggle(id) {
  var el   = document.getElementById(id);
  var chev = document.getElementById('chev-' + id);
  if (!el) return;
  var open = el.style.display !== 'none';
  el.style.display = open ? 'none' : 'block';
  if (chev) chev.style.transform = open ? 'rotate(-90deg)' : '';
}

// ── Cascade filtres ────────────────────────────────────────────────────────────
(function() {
  var selRncp = document.getElementById('af-rncp');
  var selAt   = document.getElementById('af-at');
  var selComp = document.getElementById('af-comp');
  var selSeq  = document.getElementById('af-seq');
  var selMod  = document.getElementById('af-mod');
  var counter = document.getElementById('af-count');

  var allAtOpts   = Array.from(selAt.options).slice(1);
  var allCompOpts = Array.from(selComp.options).slice(1);
  var allSeqOpts  = Array.from(selSeq.options).slice(1);
  var allModOpts  = Array.from(selMod.options).slice(1);

  function rebuildSelect(sel, placeholder, opts) {
    var cur = sel.value;
    while (sel.options.length > 0) sel.remove(0);
    var ph = document.createElement('option'); ph.value = ''; ph.textContent = placeholder; sel.appendChild(ph);
    opts.forEach(function(o) { sel.appendChild(o); });
    sel.value = (cur && Array.from(sel.options).some(function(o){ return o.value===cur; })) ? cur : '';
  }

  function cascade() {
    var rId = selRncp.value;
    var aId = selAt.value;
    var cId = selComp.value;
    var sId = selSeq.value;

    // AT : filtré par RNCP
    var atOpts = rId ? allAtOpts.filter(function(o){ return o.dataset.rncp === rId; }) : allAtOpts.slice();
    rebuildSelect(selAt, 'Toutes les AT', atOpts);
    if (aId && !selAt.value) aId = '';

    // Comp : filtré par AT
    aId = selAt.value;
    var compOpts = aId ? allCompOpts.filter(function(o){ return o.dataset.at === aId; }) : allCompOpts.slice();
    rebuildSelect(selComp, 'Toutes les compétences', compOpts);
    if (cId && !selComp.value) cId = '';

    // Seq : filtré par Comp
    cId = selComp.value;
    var seqOpts = cId ? allSeqOpts.filter(function(o){ return o.dataset.comp === cId; }) : allSeqOpts.slice();
    rebuildSelect(selSeq, 'Toutes les séquences', seqOpts);
    if (sId && !selSeq.value) sId = '';

    // Séance : filtrée par Seq
    sId = selSeq.value;
    var modOpts = sId ? allModOpts.filter(function(o){ return o.dataset.seq === sId; }) : allModOpts.slice();
    rebuildSelect(selMod, 'Toutes les séances', modOpts);

    applyFilter();
  }

  function applyFilter() {
    var rId = selRncp.value;
    var aId = selAt.value;
    var cId = selComp.value;
    var sId = selSeq.value;
    var mId = selMod.value;

    var isFiltered = rId || aId || cId || sId || mId;
    var visibleCount = 0;

    // Filtrer séances
    document.querySelectorAll('.af-module-row').forEach(function(row) {
      var show = true;
      if (mId  && row.dataset.modId   !== mId)  show = false;
      if (sId  && row.dataset.seqId   !== sId)  show = false;
      if (cId  && row.dataset.compId  !== cId)  show = false;
      if (aId  && row.dataset.atId    !== aId)  show = false;
      if (rId  && row.dataset.rncpId  !== rId)  show = false;
      row.style.display = show ? '' : 'none';
      if (show) visibleCount++;
    });

    // Afficher/masquer les nœuds séquence
    document.querySelectorAll('.af-seq-node').forEach(function(node) {
      var hasVisible = node.querySelectorAll('.af-module-row:not([style*="display: none"]):not([style*="display:none"])').length > 0
                    || (!sId && !mId && !cId && !aId && !rId);
      if (isFiltered) {
        // Forcer ouverture si des séances sont visibles dans cette séquence
        var inner = node.querySelector('[id^="g"]');
        if (inner && inner.tagName !== 'DIV') return;
        var seqHasVisible = Array.from(node.querySelectorAll('.af-module-row')).some(function(r){ return r.style.display !== 'none'; });
        node.style.display = seqHasVisible ? '' : 'none';
        if (seqHasVisible) {
          // ouvrir la séquence
          var body = node.querySelector('[style*="display:none"]');
          if (body) { body.style.display = 'block'; var chev = document.getElementById('chev-'+body.id); if(chev) chev.style.transform=''; }
        }
      } else {
        node.style.display = '';
      }
    });

    // Afficher/masquer les nœuds compétence
    document.querySelectorAll('.af-comp-node').forEach(function(node) {
      if (!isFiltered) { node.style.display = ''; return; }
      var compHasVisible = Array.from(node.querySelectorAll('.af-module-row')).some(function(r){ return r.style.display !== 'none'; })
                        || Array.from(node.querySelectorAll('.af-seq-node')).some(function(s){ return s.style.display !== 'none'; });
      node.style.display = compHasVisible ? '' : 'none';
    });

    // Afficher/masquer les nœuds AT
    document.querySelectorAll('.af-at-node').forEach(function(node) {
      if (!isFiltered) { node.style.display = ''; return; }
      var atHasVisible = Array.from(node.querySelectorAll('.af-module-row')).some(function(r){ return r.style.display !== 'none'; })
                      || Array.from(node.querySelectorAll('.af-comp-node')).some(function(c){ return c.style.display !== 'none'; });
      node.style.display = atHasVisible ? '' : 'none';
    });

    // Afficher/masquer les cartes entières
    document.querySelectorAll('.access-grant-card').forEach(function(card) {
      if (!isFiltered) { card.style.display = ''; return; }
      var cardHasVisible = Array.from(card.querySelectorAll('.af-module-row')).some(function(r){ return r.style.display !== 'none'; });
      card.style.display = cardHasVisible ? '' : 'none';
    });

    // Compteur
    if (isFiltered) {
      counter.style.display = 'block';
      counter.textContent = visibleCount + ' séance' + (visibleCount > 1 ? 's' : '') + ' affichée' + (visibleCount > 1 ? 's' : '');
    } else {
      counter.style.display = 'none';
    }
  }

  selRncp.addEventListener('change', cascade);
  selAt.addEventListener('change',   function(){ cascade(); });
  selComp.addEventListener('change',  function(){ cascade(); });
  selSeq.addEventListener('change',   function(){ cascade(); });
  selMod.addEventListener('change',   function(){ applyFilter(); });

  // ── Replier / Déplier tout ──────────────────────────────────────────────────
  var _folded = false;
  window.accessFoldToggle = function() {
    _folded = !_folded;
    var btn = document.getElementById('af-fold');
    if (_folded) {
      btn.innerHTML = '<i class="fas fa-expand-alt" style="margin-right:4px"></i>Tout déplier';
    } else {
      btn.innerHTML = '<i class="fas fa-compress-alt" style="margin-right:4px"></i>Tout replier';
    }
    // Tous les contenus pliables : ceux qui ont un id commençant par "g" (AT, Comp, Seq)
    document.querySelectorAll('[id^="g"]').forEach(function(el) {
      if (el.classList.contains('access-grant-card') || el.id === 'access-items') return;
      el.style.display = _folded ? 'none' : 'block';
      var chev = document.getElementById('chev-' + el.id);
      if (chev) chev.style.transform = _folded ? 'rotate(-90deg)' : '';
    });
  };

  window.accessFilterReset = function() {
    selRncp.value = ''; cascade();
    selAt.value = ''; selComp.value = ''; selSeq.value = ''; selMod.value = '';
    rebuildSelect(selAt,   'Toutes les AT',           allAtOpts.slice());
    rebuildSelect(selComp, 'Toutes les compétences',  allCompOpts.slice());
    rebuildSelect(selSeq,  'Toutes les séquences',    allSeqOpts.slice());
    rebuildSelect(selMod,  'Toutes les séances',      allModOpts.slice());
    applyFilter();
  };
})();
</script>

<?php renderFooter(); ?>
