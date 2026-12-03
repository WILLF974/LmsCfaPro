<?php
require_once dirname(dirname(__DIR__)) . '/config/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/layout.php';
requirePedagogy();

$pdo    = getDB();
$userId = (int)$_SESSION['user_id'];

// ── Paramètres URL ────────────────────────────────────────────────────────────
$year      = max(2020, min(2035, (int)($_GET['y']      ?? date('Y'))));
$cohortId  = (int)($_GET['cohort'] ?? 0);
$rncpFilter = (int)($_GET['rncp']  ?? 0);
$yearStart = mktime(0, 0, 0, 1,  1, $year);
$yearDays  = (int)date('z', mktime(0, 0, 0, 12, 31, $year)) + 1;

// ── POST ──────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action  = $_POST['action']     ?? '';
    $planId  = (int)($_POST['plan_id']    ?? 0);
    $pCohort = (int)($_POST['cohort_id']  ?? 0);
    $pSeq    = (int)($_POST['sequence_id'] ?? 0);
    $pStart  = $_POST['planned_start'] ?? '';
    $pEnd    = $_POST['planned_end']   ?? '';
    $pHours  = floatval($_POST['planned_hours'] ?? 0) ?: null;
    $pNotes  = trim($_POST['notes'] ?? '') ?: null;

    if ($action === 'save_plan' && $pCohort && $pSeq && $pStart && $pEnd && $pEnd >= $pStart) {
        $pdo->prepare("
            INSERT INTO sequence_plans
                (cohort_id,sequence_id,planned_start,planned_end,planned_hours,notes,created_by)
            VALUES (?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE
                planned_start=VALUES(planned_start), planned_end=VALUES(planned_end),
                planned_hours=VALUES(planned_hours), notes=VALUES(notes),
                created_by=VALUES(created_by), updated_at=NOW()
        ")->execute([$pCohort, $pSeq, $pStart, $pEnd, $pHours, $pNotes, $userId]);
        setFlash('success', 'Plan enregistré.');
    } elseif ($action === 'delete_plan' && $planId) {
        $pdo->prepare("DELETE FROM sequence_plans WHERE id=?")->execute([$planId]);
        setFlash('success', 'Plan supprimé.');
    } else {
        setFlash('error', 'Données invalides.');
    }
    redirect(url('pedagogy/planning/index.php?' . http_build_query(['y'=>$year,'cohort'=>$cohortId,'rncp'=>$rncpFilter])));
}

// ── Données de référence ──────────────────────────────────────────────────────
$cohorts = $pdo->query("
    SELECT c.id, c.name, c.rncp_title_id, rt.rncp_code
    FROM cohorts c
    LEFT JOIN rncp_titles rt ON c.rncp_title_id = rt.id
    ORDER BY c.name
")->fetchAll();

$allRncp = $pdo->query("SELECT id,rncp_code,title FROM rncp_titles WHERE status='active' ORDER BY rncp_code")->fetchAll();
$allAT   = $pdo->query("SELECT id,rncp_title_id,code,title FROM activity_types ORDER BY rncp_title_id,order_num")->fetchAll();
$allComp = $pdo->query("SELECT id,activity_type_id,code,title FROM competencies ORDER BY activity_type_id,order_num")->fetchAll();
$allSeq  = $pdo->query("SELECT id,competency_id,title FROM sequences ORDER BY competency_id,order_num")->fetchAll();

// ── Séquences avec hiérarchie + volume théorique ──────────────────────────────
$whereRncp = $rncpFilter ? "AND rt.id = $rncpFilter" : '';
$seqRows = $pdo->query("
    SELECT seq.id, seq.title, seq.order_num, seq.competency_id, seq.is_published,
           c.id AS comp_id, c.code AS comp_code, c.title AS comp_title, c.activity_type_id,
           at.id AS at_id, at.code AS at_code, at.title AS at_title, at.order_num AS at_order, at.rncp_title_id,
           rt.id AS rncp_id, rt.rncp_code, rt.title AS rncp_title,
           COALESCE(SUM(m.duration_hours),0) AS theoretical_hours,
           COUNT(m.id) AS nb_modules
    FROM sequences seq
    JOIN competencies c   ON seq.competency_id     = c.id
    JOIN activity_types at ON c.activity_type_id   = at.id
    JOIN rncp_titles rt   ON at.rncp_title_id      = rt.id
    LEFT JOIN modules m   ON m.sequence_id          = seq.id AND m.is_published = 1
    WHERE 1=1 $whereRncp
    GROUP BY seq.id
    ORDER BY rt.rncp_code, at.order_num, c.order_num, seq.order_num
")->fetchAll();

// ── Plans pour l'année (chevauchement avec l'année sélectionnée) ───────────────
$planWhere  = $cohortId ? "AND sp.cohort_id = $cohortId" : '';
$planStmt = $pdo->prepare("
    SELECT sp.*, co.name AS cohort_name
    FROM sequence_plans sp
    JOIN cohorts co ON sp.cohort_id = co.id
    WHERE sp.planned_start <= ? AND sp.planned_end >= ? $planWhere
    ORDER BY co.name, sp.planned_start
");
$planStmt->execute([
    date('Y-m-d', mktime(0,0,0,12,31,$year)),
    date('Y-m-d', $yearStart),
]);
$planRows = $planStmt->fetchAll();

// Indexer plans : [sequence_id][cohort_id] = plan
$planIndex = [];
foreach ($planRows as $p) {
    $planIndex[(int)$p['sequence_id']][(int)$p['cohort_id']] = $p;
}

// ── Arbre hiérarchique (top-down : tous les AT/Comp, même sans séquences) ──────
// Index des séquences par competency_id
$seqsByComp = [];
foreach ($seqRows as $s) { $seqsByComp[(int)$s['comp_id']][] = $s; }

// Index AT par rncp_title_id
$atByRncp = [];
foreach ($allAT as $at) { $atByRncp[(int)$at['rncp_title_id']][(int)$at['id']] = $at; }

// Index Compétences par activity_type_id
$compByAt = [];
foreach ($allComp as $c) { $compByAt[(int)$c['activity_type_id']][(int)$c['id']] = $c; }

// Construction top-down depuis les RNCP actifs
$tree = [];
foreach ($allRncp as $r) {
    $rk = (int)$r['id'];
    if ($rncpFilter && $rk !== $rncpFilter) continue;
    if (empty($atByRncp[$rk])) continue;
    $tree[$rk] = ['code'=>$r['rncp_code'],'title'=>$r['title'],'ats'=>[]];
    foreach ($atByRncp[$rk] as $atId => $at) {
        $tree[$rk]['ats'][$atId] = ['code'=>$at['code'],'title'=>$at['title'],'comps'=>[]];
        foreach ($compByAt[$atId] ?? [] as $cId => $comp) {
            $tree[$rk]['ats'][$atId]['comps'][$cId] = [
                'code'  => $comp['code'],
                'title' => $comp['title'],
                'seqs'  => $seqsByComp[$cId] ?? [],
            ];
        }
    }
}

// ── Mois pour l'en-tête Gantt ─────────────────────────────────────────────────
$monthNames  = ['Jan','Fév','Mar','Avr','Mai','Juin','Juil','Août','Sep','Oct','Nov','Déc'];
$monthFull   = ['Janvier','Février','Mars','Avril','Mai','Juin','Juillet','Août','Septembre','Octobre','Novembre','Décembre'];
$months = [];
for ($m = 1; $m <= 12; $m++) {
    $days = (int)date('t', mktime(0,0,0,$m,1,$year));
    $months[] = ['name'=>$monthNames[$m-1],'full'=>$monthFull[$m-1],'days'=>$days,'pct'=>round($days/$yearDays*100, 4),'num'=>$m];
}

// ── Calcul position barre Gantt ───────────────────────────────────────────────
function ganttBar(string $start, string $end, int $yearStart, int $yearDays): array {
    $s = strtotime($start);
    $e = strtotime($end) + 86399;
    $leftDay  = ($s - $yearStart) / 86400;
    $rightDay = ($e - $yearStart) / 86400;
    if ($rightDay <= 0 || $leftDay >= $yearDays) return ['visible'=>false,'left'=>0,'width'=>0];
    $leftDay  = max(0, $leftDay);
    $rightDay = min($yearDays, $rightDay);
    return [
        'visible' => true,
        'left'    => round($leftDay / $yearDays * 100, 4),
        'width'   => round(max(0.5, ($rightDay - $leftDay) / $yearDays * 100), 4),
    ];
}

// ── Couleurs par cohorte ──────────────────────────────────────────────────────
$palette = ['#6366f1','#10b981','#f59e0b','#ef4444','#8b5cf6','#0ea5e9','#ec4899','#14b8a6','#f97316','#84cc16'];
$cohortColors = [];
foreach ($cohorts as $i => $co) {
    $cohortColors[$co['id']] = $palette[$i % count($palette)];
}

// ── Stats globales ────────────────────────────────────────────────────────────
$totalSeqs    = count($seqRows);
$plannedSeqs  = 0;
$totalPlanH   = 0;
$totalTheoH   = 0;
foreach ($seqRows as $s) {
    $hasAny = !empty($planIndex[(int)$s['id']]);
    if ($cohortId) $hasAny = !empty($planIndex[(int)$s['id']][$cohortId]);
    if ($hasAny) $plannedSeqs++;
    $totalTheoH += (float)$s['theoretical_hours'];
}
foreach ($planRows as $p) { $totalPlanH += (float)($p['planned_hours'] ?? 0); }

renderHead('Planning pédagogique');
renderSidebar('pedagogy');
renderTopbar('Planning pédagogique', [
    ['Pédagogie', url('pedagogy/index.php')],
    ['Planning', ''],
]);
?>
<style>
.g-wrap      { overflow-x:auto; }
.g-table     { min-width:900px; width:100%; border-collapse:collapse; table-layout:fixed; }
.g-col-label { width:230px; }
.g-col-tl    { /* flex 1 */ }
.g-col-hrs   { width:72px; }
.g-col-act   { width:52px; }

.g-th        { padding:7px 10px; font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--text-muted); background:var(--bg-card); border-bottom:2px solid var(--border-color); position:sticky; top:0; z-index:10; }
.g-th-label  { text-align:left; }
.g-th-hrs    { text-align:center; }

.g-rncp-row  { background:rgba(139,92,246,.1); }
.g-at-row    { background:rgba(245,158,11,.07); }
.g-comp-row  { background:rgba(239,68,68,.05); }
.g-seq-row   { background:transparent; transition:background .12s; }
.g-seq-row:hover { background:var(--bg-elevated); }

.g-rncp-label { font-weight:800; font-size:12px; color:#a78bfa; padding:7px 10px 7px 10px; cursor:pointer; user-select:none; }
.g-at-label   { font-weight:700; font-size:11px; color:#f59e0b; padding:6px 10px 6px 20px; }
.g-comp-label { font-weight:600; font-size:11px; color:#f87171; padding:5px 10px 5px 32px; }
.g-seq-label  { font-size:12px; color:var(--text-secondary); padding:4px 8px 4px 44px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:0; }

.g-tl-cell   { position:relative; padding:0; height:36px; }
.g-grid      { display:flex; position:absolute; inset:0; pointer-events:none; }
.g-grid-col  { height:100%; border-right:1px solid rgba(255,255,255,.05); flex-shrink:0; }
.g-grid-col:nth-child(odd) { background:rgba(255,255,255,.015); }
.g-month-hdr { display:flex; }
.g-month-hdr-col { text-align:center; font-size:10px; font-weight:700; color:var(--text-muted); padding:7px 2px; border-right:1px solid var(--border-color); box-sizing:border-box; white-space:nowrap; overflow:hidden; }

.g-bar-wrap  { position:absolute; inset:0; overflow:hidden; }
.g-bar       { position:absolute; top:6px; height:24px; border-radius:5px; display:flex; align-items:center; padding:0 8px; font-size:10px; font-weight:700; color:white; cursor:pointer; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; box-shadow:0 1px 4px rgba(0,0,0,.25); transition:filter .12s,transform .1s; }
.g-bar:hover { filter:brightness(1.15); transform:scaleY(1.05); }
.g-bar-multi { top:6px; height:10px; border-radius:3px; }
.g-bar-multi + .g-bar-multi { top:20px; }

.g-add-btn   { position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); opacity:0; transition:opacity .15s; }
.g-seq-row:hover .g-add-btn { opacity:1; }

.g-hrs-cell  { text-align:center; font-size:11px; color:var(--text-muted); vertical-align:middle; padding:0 4px; }
.g-act-cell  { text-align:center; vertical-align:middle; padding:0 4px; }

.collapse-target { }
.collapsed .collapse-target { display:none; }

.today-line  { position:absolute; top:0; bottom:0; width:2px; background:rgba(239,68,68,.6); z-index:2; pointer-events:none; }
</style>

<div class="page-content fade-in">
  <?= renderFlash() ?>

  <!-- ── Barre de contrôles ────────────────────────────────────────────────── -->
  <div class="card" style="margin-bottom:16px">
    <div class="card-body" style="padding:12px 18px">
      <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
        <!-- Navigation année -->
        <div style="display:flex;align-items:center;gap:6px">
          <a href="?<?= http_build_query(['y'=>$year-1,'cohort'=>$cohortId,'rncp'=>$rncpFilter]) ?>"
             class="btn btn-ghost btn-sm" style="padding:5px 9px"><i class="fas fa-chevron-left"></i></a>
          <span style="font-size:18px;font-weight:800;color:var(--text-primary);min-width:56px;text-align:center"><?= $year ?></span>
          <a href="?<?= http_build_query(['y'=>$year+1,'cohort'=>$cohortId,'rncp'=>$rncpFilter]) ?>"
             class="btn btn-ghost btn-sm" style="padding:5px 9px"><i class="fas fa-chevron-right"></i></a>
          <?php if ($year != date('Y')): ?>
          <a href="?<?= http_build_query(['y'=>date('Y'),'cohort'=>$cohortId,'rncp'=>$rncpFilter]) ?>"
             class="btn btn-ghost btn-sm" style="font-size:11px">Aujourd'hui</a>
          <?php endif; ?>
        </div>

        <div style="width:1px;height:24px;background:var(--border-color)"></div>

        <!-- Filtre cohorte -->
        <div style="display:flex;align-items:center;gap:6px">
          <label style="font-size:11px;color:var(--text-muted);white-space:nowrap">
            <i class="fas fa-layer-group" style="margin-right:3px"></i>Cohorte
          </label>
          <select name="cohort" class="form-control" style="font-size:12px;width:200px" onchange="this.form.submit()">
            <option value="">— Toutes les cohortes —</option>
            <?php foreach ($cohorts as $co): ?>
            <option value="<?= $co['id'] ?>" <?= $cohortId==$co['id']?'selected':'' ?>>
              <?= e($co['name']) ?><?= $co['rncp_code'] ? ' ('.$co['rncp_code'].')' : '' ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>

        <!-- Filtre RNCP -->
        <div style="display:flex;align-items:center;gap:6px">
          <label style="font-size:11px;color:var(--text-muted);white-space:nowrap">
            <i class="fas fa-certificate" style="margin-right:3px"></i>RNCP
          </label>
          <select name="rncp" class="form-control" style="font-size:12px;width:200px" onchange="this.form.submit()">
            <option value="">— Tous —</option>
            <?php foreach ($allRncp as $r): ?>
            <option value="<?= $r['id'] ?>" <?= $rncpFilter==$r['id']?'selected':'' ?>>
              <?= e($r['rncp_code']) ?> — <?= e(mb_substr($r['title'],0,40)) ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>

        <input type="hidden" name="y" value="<?= $year ?>">
        <?php if ($rncpFilter || $cohortId): ?>
        <a href="?y=<?= $year ?>" class="btn btn-ghost btn-sm"><i class="fas fa-times"></i> Réinitialiser</a>
        <?php endif; ?>

        <div style="margin-left:auto">
          <button type="button" class="btn btn-primary btn-sm" onclick="openPlanModal()">
            <i class="fas fa-plus"></i> Planifier une séquence
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- ── Stats ─────────────────────────────────────────────────────────────── -->
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin-bottom:16px">
    <?php
    $unplanned = $totalSeqs - $plannedSeqs;
    $coverPct  = $totalSeqs > 0 ? round($plannedSeqs/$totalSeqs*100) : 0;
    foreach ([
        ['fas fa-list-ol','#6366f1','Séquences','plan',$totalSeqs.' séquence'.($totalSeqs>1?'s':'')],
        ['fas fa-check-circle','#10b981','Planifiées','plan',$plannedSeqs.' ('.$coverPct.'%)'],
        ['fas fa-exclamation-circle','#f59e0b','Non planifiées','plan',$unplanned],
        ['fas fa-clock','#8b5cf6','Volume planifié','plan',($totalPlanH>0?$totalPlanH.'h':'-')],
    ] as [$icon,$color,$label,,$val]):
    ?>
    <div class="card">
      <div class="card-body" style="padding:12px 14px;display:flex;align-items:center;gap:10px">
        <div style="width:32px;height:32px;border-radius:8px;background:<?= $color ?>20;display:flex;align-items:center;justify-content:center;flex-shrink:0">
          <i class="<?= $icon ?>" style="color:<?= $color ?>;font-size:14px"></i>
        </div>
        <div>
          <div style="font-weight:800;font-size:17px;color:var(--text-primary);line-height:1"><?= $val ?></div>
          <div style="font-size:10px;color:var(--text-muted);margin-top:2px"><?= $label ?></div>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- ── Légende cohortes ────────────────────────────────────────────────────── -->
  <?php if (!$cohortId && !empty($cohorts)): ?>
  <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px;padding:10px 14px;background:var(--bg-card);border:1px solid var(--border-color);border-radius:var(--radius-lg)">
    <span style="font-size:11px;color:var(--text-muted);align-self:center;margin-right:4px">Cohortes :</span>
    <?php foreach ($cohorts as $co): ?>
    <a href="?<?= http_build_query(['y'=>$year,'cohort'=>$co['id'],'rncp'=>$rncpFilter]) ?>"
       style="display:inline-flex;align-items:center;gap:5px;text-decoration:none;padding:3px 10px;border-radius:99px;border:1px solid <?= $cohortColors[$co['id']] ?>40;font-size:11px;font-weight:600;color:<?= $cohortColors[$co['id']] ?>">
      <span style="width:8px;height:8px;border-radius:50%;background:<?= $cohortColors[$co['id']] ?>;display:inline-block"></span>
      <?= e($co['name']) ?>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (empty($tree)): ?>
  <div class="card">
    <div class="empty-state" style="padding:60px">
      <div class="icon"><i class="fas fa-project-diagram"></i></div>
      <h3>Aucune séquence</h3>
      <p>Créez d'abord des séquences dans le référentiel RNCP.</p>
      <a href="<?= url('pedagogy/sequences/index.php') ?>" class="btn btn-primary">
        <i class="fas fa-list-ol"></i> Gérer les séquences
      </a>
    </div>
  </div>
  <?php else: ?>

  <!-- ── Gantt ────────────────────────────────────────────────────────────── -->
  <?php
  // Ligne "aujourd'hui"
  $todayBar = ganttBar(date('Y-m-d'), date('Y-m-d'), $yearStart, $yearDays);
  $todayLeftPct = $todayBar['visible'] ? $todayBar['left'] : -1;
  ?>
  <div class="card">
    <div class="g-wrap">
      <table class="g-table">
        <colgroup>
          <col class="g-col-label">
          <col style="min-width:600px">
          <col class="g-col-hrs">
          <col class="g-col-act">
        </colgroup>
        <thead>
          <tr>
            <th class="g-th g-th-label">Séquence</th>
            <th class="g-th" style="padding:0">
              <div class="g-month-hdr">
                <?php foreach ($months as $m): ?>
                <div class="g-month-hdr-col" style="width:<?= $m['pct'] ?>%;flex-shrink:0">
                  <?= $m['name'] ?>
                </div>
                <?php endforeach; ?>
              </div>
            </th>
            <th class="g-th g-th-hrs">VH prévu</th>
            <th class="g-th"></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($tree as $rncpId => $rncpNode): ?>

          <!-- ── RNCP ── -->
          <tr class="g-rncp-row" data-group="rncp-<?= $rncpId ?>" onclick="toggleGroup(<?= $rncpId ?>)" style="cursor:pointer">
            <td class="g-rncp-label" colspan="4">
              <i class="fas fa-chevron-down" id="ico-<?= $rncpId ?>" style="font-size:9px;margin-right:6px;transition:transform .2s"></i>
              <i class="fas fa-certificate" style="color:#a78bfa;margin-right:6px;font-size:10px"></i>
              <?= e($rncpNode['code']) ?> — <?= e(mb_substr($rncpNode['title'],0,70)) ?>
            </td>
          </tr>

          <tbody id="grp-<?= $rncpId ?>">
          <?php foreach ($rncpNode['ats'] as $atId => $atNode): ?>

            <!-- ── AT ── -->
            <tr class="g-at-row">
              <td class="g-at-label" colspan="4">
                <i class="fas fa-layer-group" style="color:#f59e0b;margin-right:5px;font-size:10px"></i>
                <strong><?= e($atNode['code']) ?></strong> — <?= e(mb_substr($atNode['title'],0,65)) ?>
              </td>
            </tr>

            <?php foreach ($atNode['comps'] as $compId => $compNode): ?>

            <!-- ── Compétence ── -->
            <tr class="g-comp-row">
              <td class="g-comp-label" colspan="4">
                <i class="fas fa-bullseye" style="color:#f87171;margin-right:5px;font-size:9px"></i>
                <strong><?= e($compNode['code']) ?></strong> — <?= e(mb_substr($compNode['title'],0,60)) ?>
              </td>
            </tr>

            <?php foreach ($compNode['seqs'] as $seq):
              $seqPlans  = $planIndex[(int)$seq['id']] ?? [];
              $hasPlan   = !empty($seqPlans);
              $isPubl    = (bool)$seq['is_published'];
              $theoH     = (float)$seq['theoretical_hours'];

              // Plans à afficher : si filtre cohorte, 1 seul; sinon tous
              $barsToShow = $cohortId
                  ? (isset($seqPlans[$cohortId]) ? [$cohortId => $seqPlans[$cohortId]] : [])
                  : $seqPlans;
              $nbBars = count($barsToShow);
              $rowH   = $nbBars > 1 ? 40 : 36;

              // Volume planifié total pour cette séquence (tous plans affichés)
              $planHours = 0;
              foreach ($barsToShow as $p) { $planHours += (float)($p['planned_hours'] ?? 0); }
            ?>
            <tr class="g-seq-row" style="height:<?= $rowH ?>px">
              <!-- Label -->
              <td class="g-seq-label" title="<?= e($seq['title']) ?><?= !$isPubl ? ' (masqué)' : '' ?>">
                <?php if (!$isPubl): ?><i class="fas fa-eye-slash" style="color:var(--text-faint);font-size:9px;margin-right:3px"></i><?php endif; ?>
                <?= e(mb_substr($seq['title'],0,30)) ?><?= mb_strlen($seq['title'])>30?'…':'' ?>
              </td>

              <!-- Timeline -->
              <td class="g-tl-cell" style="height:<?= $rowH ?>px">
                <!-- Grille mois -->
                <div class="g-grid">
                  <?php foreach ($months as $m): ?>
                  <div class="g-grid-col" style="width:<?= $m['pct'] ?>%;flex-shrink:0"></div>
                  <?php endforeach; ?>
                  <?php if ($todayLeftPct >= 0): ?>
                  <div class="today-line" style="left:<?= $todayLeftPct ?>%"></div>
                  <?php endif; ?>
                </div>

                <!-- Barres des plans -->
                <div class="g-bar-wrap">
                  <?php
                  $barIdx = 0;
                  foreach ($barsToShow as $cid => $plan):
                    $bar   = ganttBar($plan['planned_start'], $plan['planned_end'], $yearStart, $yearDays);
                    if (!$bar['visible']) continue;
                    $color = $cohortColors[$cid] ?? '#6366f1';
                    $topPx = $nbBars > 1 ? (4 + $barIdx * 18) : 6;
                    $hPx   = $nbBars > 1 ? 14 : 24;
                    $label = $nbBars > 1
                        ? e($plan['cohort_name'])
                        : (formatDate($plan['planned_start']).' → '.formatDate($plan['planned_end'])
                            .($plan['planned_hours'] ? ' · '.$plan['planned_hours'].'h' : ''));
                    $barIdx++;
                  ?>
                  <div class="g-bar"
                       style="left:<?= $bar['left'] ?>%;width:<?= $bar['width'] ?>%;background:<?= $color ?>;top:<?= $topPx ?>px;height:<?= $hPx ?>px"
                       title="<?= e($plan['cohort_name']) ?> : <?= formatDate($plan['planned_start']) ?> → <?= formatDate($plan['planned_end']) ?><?= $plan['planned_hours'] ? ' · '.$plan['planned_hours'].'h' : '' ?><?= $plan['notes'] ? "\n".$plan['notes'] : '' ?>"
                       onclick='openPlanModal(<?= htmlspecialchars(json_encode([
                           "plan_id"       => (int)$plan["id"],
                           "cohort_id"     => (int)$cid,
                           "sequence_id"   => (int)$seq["id"],
                           "planned_start" => $plan["planned_start"],
                           "planned_end"   => $plan["planned_end"],
                           "planned_hours" => $plan["planned_hours"] ? (float)$plan["planned_hours"] : "",
                           "notes"         => $plan["notes"] ?? "",
                       ]), ENT_QUOTES) ?>)'>
                    <?= e(mb_substr($label, 0, 40)) ?>
                  </div>
                  <?php endforeach; ?>

                  <!-- Bouton + si aucun plan (ou filtre cohorte sans plan) -->
                  <?php if (empty($barsToShow)): ?>
                  <button class="g-add-btn btn btn-ghost btn-sm"
                          style="font-size:11px;padding:2px 8px;border:1px dashed var(--border-color)"
                          onclick='openPlanModal(<?= htmlspecialchars(json_encode([
                              "plan_id"       => 0,
                              "cohort_id"     => $cohortId ?: 0,
                              "sequence_id"   => (int)$seq["id"],
                              "planned_start" => "",
                              "planned_end"   => "",
                              "planned_hours" => "",
                              "notes"         => "",
                          ]), ENT_QUOTES) ?>)'>
                    <i class="fas fa-plus"></i> Planifier
                  </button>
                  <?php endif; ?>
                </div>
              </td>

              <!-- Volume horaire -->
              <td class="g-hrs-cell">
                <?php if ($planHours > 0): ?>
                  <span style="font-weight:700;color:var(--primary-light)"><?= $planHours ?>h</span>
                  <?php if ($theoH > 0): ?>
                  <br><span style="font-size:9px;color:<?= $planHours>=$theoH?'#10b981':'#f59e0b' ?>">/ <?= $theoH ?>h</span>
                  <?php endif; ?>
                <?php elseif ($theoH > 0): ?>
                  <span style="font-size:10px;color:var(--text-faint)"><?= $theoH ?>h<br><span style="font-size:9px">théo.</span></span>
                <?php else: ?>
                  <span style="color:var(--text-faint)">—</span>
                <?php endif; ?>
              </td>

              <!-- Actions -->
              <td class="g-act-cell">
                <?php if ($hasPlan && $cohortId && isset($seqPlans[$cohortId])): ?>
                <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer ce plan ?')">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="delete_plan">
                  <input type="hidden" name="plan_id" value="<?= $seqPlans[$cohortId]['id'] ?>">
                  <button type="submit" class="btn btn-ghost btn-sm" style="color:var(--danger);padding:3px 6px" title="Supprimer le plan">
                    <i class="fas fa-trash" style="font-size:11px"></i>
                  </button>
                </form>
                <?php elseif (!$hasPlan): ?>
                <button class="btn btn-ghost btn-sm" style="padding:3px 6px;color:var(--primary-light)"
                        onclick='openPlanModal(<?= htmlspecialchars(json_encode(["plan_id"=>0,"cohort_id"=>$cohortId,"sequence_id"=>(int)$seq["id"],"planned_start"=>"","planned_end"=>"","planned_hours"=>"","notes"=>""]), ENT_QUOTES) ?>)'
                        title="Planifier cette séquence">
                  <i class="fas fa-plus" style="font-size:11px"></i>
                </button>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; // seqs ?>
            <?php if (empty($compNode['seqs'])): ?>
            <tr class="g-seq-row" style="height:30px">
              <td colspan="4" style="padding:3px 10px 3px 56px;font-size:11px;color:var(--text-faint);font-style:italic">
                <i class="fas fa-info-circle" style="font-size:9px;margin-right:5px"></i>Aucune séquence —
                <a href="<?= url('pedagogy/sequences/create.php') ?>" style="color:var(--primary-light);font-style:normal">Créer une séquence</a>
              </td>
            </tr>
            <?php endif; ?>
            <?php endforeach; // comps ?>
            <?php if (empty($atNode['comps'])): ?>
            <tr class="g-seq-row" style="height:30px">
              <td colspan="4" style="padding:3px 10px 3px 32px;font-size:11px;color:var(--text-faint);font-style:italic">
                <i class="fas fa-info-circle" style="font-size:9px;margin-right:5px"></i>Aucune compétence définie pour cette activité type.
              </td>
            </tr>
            <?php endif; ?>
          <?php endforeach; // ats ?>
          </tbody><!-- /grp -->

        <?php endforeach; // rncp ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>
</div>

<!-- ── Modal planification ─────────────────────────────────────────────────── -->
<div id="modal-plan" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.72);z-index:1000;align-items:center;justify-content:center">
  <div class="card" style="width:600px;max-width:96vw;max-height:94vh;display:flex;flex-direction:column">
    <div class="card-header" style="flex-shrink:0">
      <h3 class="card-title" id="modal-plan-title">
        <i class="fas fa-calendar-alt" style="color:var(--primary-light)"></i>
        <span id="modal-plan-heading">Planifier une séquence</span>
      </h3>
      <button onclick="closePlanModal()" class="btn-icon"><i class="fas fa-times"></i></button>
    </div>
    <div class="card-body" style="flex:1;overflow-y:auto;padding:18px 22px">
      <form method="POST" id="form-plan">
        <?= csrfField() ?>
        <input type="hidden" name="action"   id="plan-action"  value="save_plan">
        <input type="hidden" name="plan_id"  id="plan-id"      value="0">

        <!-- Cohorte -->
        <div class="form-group">
          <label class="form-label"><i class="fas fa-layer-group" style="color:var(--primary-light);margin-right:5px"></i>Cohorte <span class="required">*</span></label>
          <select name="cohort_id" id="plan-cohort" class="form-control" required>
            <option value="">— Sélectionner —</option>
            <?php foreach ($cohorts as $co): ?>
            <option value="<?= $co['id'] ?>" data-color="<?= $cohortColors[$co['id']] ?>">
              <?= e($co['name']) ?><?= $co['rncp_code'] ? ' ('.$co['rncp_code'].')' : '' ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>

        <!-- Cascade RNCP → Séquence -->
        <div style="background:var(--bg-elevated);border:1px solid var(--border-color);border-radius:var(--radius-lg);padding:14px;margin-bottom:14px">
          <div style="font-size:11px;font-weight:700;color:var(--text-muted);margin-bottom:10px;text-transform:uppercase;letter-spacing:.05em">
            <i class="fas fa-sitemap" style="color:var(--primary-light);margin-right:4px"></i>Référentiel RNCP
          </div>
          <div style="display:grid;gap:8px">
            <select id="p-rncp" class="form-control" onchange="pCascadeAT(this.value)">
              <option value="">— Titre RNCP —</option>
              <?php foreach ($allRncp as $r): ?>
              <option value="<?= $r['id'] ?>"><?= e($r['rncp_code']) ?> — <?= e(mb_substr($r['title'],0,55)) ?></option>
              <?php endforeach; ?>
            </select>
            <select id="p-at" class="form-control" onchange="pCascadeComp(this.value)" disabled>
              <option value="">— Activité type —</option>
            </select>
            <select id="p-comp" class="form-control" onchange="pCascadeSeq(this.value)" disabled>
              <option value="">— Compétence —</option>
            </select>
            <select id="p-seq" name="sequence_id" class="form-control" required disabled onchange="pOnSeq(this.value)">
              <option value="">— Séquence * —</option>
            </select>
            <div id="p-seq-info" style="display:none;font-size:11px;color:var(--text-muted);padding:6px 10px;background:rgba(99,102,241,.08);border-radius:6px"></div>
          </div>
        </div>

        <!-- Dates -->
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px">
          <div>
            <label class="form-label">Début <span class="required">*</span></label>
            <input type="date" name="planned_start" id="plan-start" class="form-control" required>
          </div>
          <div>
            <label class="form-label">Fin <span class="required">*</span></label>
            <input type="date" name="planned_end" id="plan-end" class="form-control" required>
          </div>
        </div>

        <!-- Volume + notes -->
        <div style="display:grid;grid-template-columns:120px 1fr;gap:12px">
          <div>
            <label class="form-label"><i class="fas fa-clock" style="color:#8b5cf6;margin-right:4px"></i>Volume (h)</label>
            <input type="number" name="planned_hours" id="plan-hours" class="form-control" min="0" max="999" step="0.5" placeholder="ex : 12">
          </div>
          <div>
            <label class="form-label">Notes</label>
            <input type="text" name="notes" id="plan-notes" class="form-control" maxlength="255" placeholder="Remarque optionnelle…">
          </div>
        </div>

        <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:18px">
          <button type="button" class="btn btn-ghost" onclick="closePlanModal()">Annuler</button>
          <button type="submit" class="btn btn-primary" id="plan-submit-btn">
            <i class="fas fa-save"></i> Enregistrer
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
// ── Données pour la cascade ──────────────────────────────────────────────────
const _pRncp  = <?= json_encode(array_values($allRncp),  JSON_UNESCAPED_UNICODE) ?>;
const _pAT    = <?= json_encode(array_values($allAT),    JSON_UNESCAPED_UNICODE) ?>;
const _pComp  = <?= json_encode(array_values($allComp),  JSON_UNESCAPED_UNICODE) ?>;
const _pSeq   = <?= json_encode(array_values($allSeq),   JSON_UNESCAPED_UNICODE) ?>;
const _defaultCohort = <?= $cohortId ?: 0 ?>;
const _year          = <?= $year ?>;

function _pFill(sel, items, valKey, labelFn, enable) {
  const ph = sel.options[0];
  sel.innerHTML = ''; sel.appendChild(ph);
  items.forEach(it => {
    const o = document.createElement('option');
    o.value = it[valKey]; o.textContent = labelFn(it); sel.appendChild(o);
  });
  sel.disabled = !enable || items.length === 0;
}
function pCascadeAT(rid)   { _pFill(document.getElementById('p-at'),   rid   ? _pAT.filter(a=>a.rncp_title_id==rid)   : [], 'id', a=>a.code+' — '+a.title,   !!rid);   pCascadeComp(''); }
function pCascadeComp(aid) { _pFill(document.getElementById('p-comp'), aid   ? _pComp.filter(c=>c.activity_type_id==aid): [], 'id', c=>c.code+' — '+c.title,   !!aid);  pCascadeSeq(''); }
function pCascadeSeq(cid)  { _pFill(document.getElementById('p-seq'),  cid   ? _pSeq.filter(s=>s.competency_id==cid)   : [], 'id', s=>s.title,               !!cid);  pOnSeq(''); }

function pOnSeq(seqId) {
  const info = document.getElementById('p-seq-info');
  if (!seqId) { info.style.display='none'; return; }
  // Could show theoretical hours here via pre-computed data
  info.style.display = 'none';
}

function _pResolveChain(seqId) {
  const seq  = _pSeq.find(s=>s.id==seqId);   if (!seq)  return null;
  const comp = _pComp.find(c=>c.id==seq.competency_id); if (!comp) return null;
  const at   = _pAT.find(a=>a.id==comp.activity_type_id); if (!at) return null;
  return { rncp_id: at.rncp_title_id, at_id: at.id, comp_id: comp.id };
}

function openPlanModal(data) {
  data = data || {};
  const isEdit = !!(data.plan_id);
  document.getElementById('modal-plan-heading').textContent = isEdit ? 'Modifier le plan' : 'Planifier une séquence';
  document.getElementById('plan-action').value  = 'save_plan';
  document.getElementById('plan-id').value      = data.plan_id || 0;
  document.getElementById('plan-cohort').value  = data.cohort_id || _defaultCohort || '';
  document.getElementById('plan-start').value   = data.planned_start || '';
  document.getElementById('plan-end').value     = data.planned_end   || '';
  document.getElementById('plan-hours').value   = data.planned_hours || '';
  document.getElementById('plan-notes').value   = data.notes || '';
  document.getElementById('plan-submit-btn').innerHTML = isEdit
    ? '<i class="fas fa-save"></i> Mettre à jour'
    : '<i class="fas fa-save"></i> Enregistrer';

  // Cascade séquence
  if (data.sequence_id) {
    const chain = _pResolveChain(data.sequence_id);
    if (chain) {
      document.getElementById('p-rncp').value = chain.rncp_id;
      pCascadeAT(chain.rncp_id);
      document.getElementById('p-at').value = chain.at_id;
      pCascadeComp(chain.at_id);
      document.getElementById('p-comp').value = chain.comp_id;
      pCascadeSeq(chain.comp_id);
      document.getElementById('p-seq').value = data.sequence_id;
    }
  } else {
    pCascadeAT(''); // reset
  }

  document.getElementById('modal-plan').style.display = 'flex';
  setTimeout(() => document.getElementById('plan-cohort').focus(), 60);
}

function closePlanModal() { document.getElementById('modal-plan').style.display = 'none'; }
document.getElementById('modal-plan').addEventListener('click', e => {
  if (e.target === document.getElementById('modal-plan')) closePlanModal();
});

// ── Collapse/expand groupes RNCP ─────────────────────────────────────────────
function toggleGroup(rncpId) {
  const grp = document.getElementById('grp-'+rncpId);
  const ico = document.getElementById('ico-'+rncpId);
  const collapsed = grp.style.display === 'none';
  grp.style.display = collapsed ? '' : 'none';
  ico.style.transform = collapsed ? '' : 'rotate(-90deg)';
}
</script>
<?php renderFooter(); ?>
