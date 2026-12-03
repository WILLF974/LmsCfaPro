<?php
/**
 * Suppression des quizzes d'un titre RNCP — usage unique, admin seulement.
 * Ne supprime que les quizzes (questions, options, tentatives).
 * Ne touche PAS aux séances, séquences, compétences, formations.
 */
require_once __DIR__ . '/config/config.php';
session_start();

if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    http_response_code(403);
    die('<p style="font-family:sans-serif;color:red">Accès refusé. Connectez-vous en tant qu\'administrateur.</p>');
}

$pdo = getDB();
$allRncp    = $pdo->query("SELECT id, rncp_code, title FROM rncp_titles ORDER BY rncp_code")->fetchAll();
$selectedId = (int)($_POST['rncp_id'] ?? 0);
$confirmed  = ($_POST['confirm'] ?? '') === 'OUI_SUPPRIMER';

/* ── Trouve tous les quiz IDs rattachés à un RNCP (4 chemins possibles) ── */
function getQuizIds(PDO $pdo, int $rncpId): array {
    $ids = [];

    // 1. Via formation_id
    $s = $pdo->prepare("SELECT q.id FROM quizzes q JOIN formations f ON q.formation_id=f.id WHERE f.rncp_title_id=?");
    $s->execute([$rncpId]);
    $ids = array_merge($ids, array_column($s->fetchAll(), 'id'));

    // 2. Via module_id → séance → séquence → compétence → AT → RNCP
    $s = $pdo->prepare("
        SELECT q.id FROM quizzes q
        JOIN modules m     ON q.module_id = m.id
        JOIN sequences s   ON m.sequence_id = s.id
        JOIN competencies c ON s.competency_id = c.id
        JOIN activity_types at ON c.activity_type_id = at.id
        WHERE at.rncp_title_id = ?
    ");
    $s->execute([$rncpId]);
    $ids = array_merge($ids, array_column($s->fetchAll(), 'id'));

    // 3. Via activity_type_id direct
    $s = $pdo->prepare("SELECT q.id FROM quizzes q JOIN activity_types at ON q.activity_type_id=at.id WHERE at.rncp_title_id=?");
    $s->execute([$rncpId]);
    $ids = array_merge($ids, array_column($s->fetchAll(), 'id'));

    // 4. Via competency_id direct
    $s = $pdo->prepare("SELECT q.id FROM quizzes q JOIN competencies c ON q.competency_id=c.id JOIN activity_types at ON c.activity_type_id=at.id WHERE at.rncp_title_id=?");
    $s->execute([$rncpId]);
    $ids = array_merge($ids, array_column($s->fetchAll(), 'id'));

    return array_values(array_unique($ids));
}

function getQuizDetails(PDO $pdo, array $ids): array {
    if (!$ids) return [];
    $in = implode(',', $ids);
    return $pdo->query("
        SELECT q.id, q.title,
               (SELECT COUNT(*) FROM quiz_questions WHERE quiz_id=q.id) nb_q,
               (SELECT COUNT(*) FROM quiz_attempts  WHERE quiz_id=q.id) nb_a
        FROM quizzes q WHERE q.id IN ($in) ORDER BY q.title
    ")->fetchAll();
}

/* ── Suppression ── */
$deleteLog = [];
$success   = false;
$error     = null;

if ($selectedId && $confirmed) {
    $qids = getQuizIds($pdo, $selectedId);
    if ($qids) {
        try {
            $pdo->beginTransaction();
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            $in = implode(',', $qids);

            $r = $pdo->exec("DELETE FROM quiz_attempt_answers WHERE attempt_id IN (SELECT id FROM quiz_attempts WHERE quiz_id IN ($in))");
            $deleteLog[] = "Réponses supprimées : $r";

            $r = $pdo->exec("DELETE FROM quiz_attempts WHERE quiz_id IN ($in)");
            $deleteLog[] = "Tentatives supprimées : $r";

            $r = $pdo->exec("DELETE FROM quiz_options WHERE question_id IN (SELECT id FROM quiz_questions WHERE quiz_id IN ($in))");
            $deleteLog[] = "Options supprimées : $r";

            $r = $pdo->exec("DELETE FROM quiz_questions WHERE quiz_id IN ($in)");
            $deleteLog[] = "Questions supprimées : $r";

            $r = $pdo->exec("DELETE FROM quizzes WHERE id IN ($in)");
            $deleteLog[] = "Quiz supprimés : $r";

            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            $pdo->commit();
            $success = true;
        } catch (Exception $ex) {
            $pdo->rollBack();
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            $error = $ex->getMessage();
        }
    } else {
        $success   = true;
        $deleteLog[] = "Aucun quiz trouvé pour ce RNCP.";
    }
}

$quizDetails = ($selectedId && !$confirmed) ? getQuizDetails($pdo, getQuizIds($pdo, $selectedId)) : [];
$selected    = null;
foreach ($allRncp as $r) { if ((int)$r['id'] === $selectedId) { $selected = $r; break; } }
?>
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"><title>Nettoyage Quiz RNCP</title>
<style>
body{font-family:system-ui,sans-serif;max-width:720px;margin:40px auto;padding:0 20px;background:#0f0f14;color:#e2e8f0}
h1{color:#f87171;margin-bottom:4px}
.sub{color:#64748b;font-size:13px;margin-bottom:24px}
.card{background:#1e1e2e;border-radius:10px;padding:20px;margin:14px 0;border:1px solid #2d2d3d}
.ok{color:#34d399}.err{color:#f87171}.warn{color:#f59e0b}
select{background:#2d2d3d;border:1px solid #3f3f5a;border-radius:6px;color:#e2e8f0;padding:8px 12px;font-size:14px;width:100%;box-sizing:border-box;margin:6px 0}
.btn{display:inline-flex;align-items:center;gap:6px;padding:9px 18px;border-radius:7px;border:none;font-size:14px;font-weight:600;cursor:pointer;text-decoration:none;margin-top:10px}
.btn-danger{background:#ef4444;color:white}.btn-ghost{background:#2d2d3d;color:#94a3b8}.btn-go{background:#f59e0b;color:#1e1e2e}
table{width:100%;border-collapse:collapse;font-size:13px;margin-top:12px}
td,th{padding:7px 10px;border-bottom:1px solid #2d2d3d;text-align:left}
th{color:#64748b;font-weight:500}
.badge{display:inline-block;padding:2px 8px;border-radius:20px;font-size:11px;font-weight:700}
.nb{color:#94a3b8;font-variant-numeric:tabular-nums}
.info{background:rgba(59,130,246,.1);border:1px solid rgba(59,130,246,.25);border-radius:8px;padding:10px 14px;font-size:12px;color:#93c5fd;margin-bottom:16px}
</style>
</head>
<body>
<h1>🗑 Suppression des quiz d'un RNCP</h1>
<p class="sub">Supprime uniquement les quiz, questions, options et tentatives — sans toucher aux séances, séquences, compétences ou formations.</p>

<?php if ($success): ?>
<div class="card" style="border-color:#34d399">
  <div class="ok" style="font-size:16px;font-weight:700;margin-bottom:10px">✅ Suppression terminée</div>
  <?php foreach ($deleteLog as $l): ?><div style="font-size:13px;color:#94a3b8;margin:3px 0">— <?= htmlspecialchars($l) ?></div><?php endforeach; ?>
  <a href="cleanup_quizzes_rncp.php" class="btn btn-ghost" style="margin-top:16px">← Recommencer</a>
</div>

<?php elseif ($error): ?>
<div class="card" style="border-color:#ef4444"><div class="err">❌ Erreur : <?= htmlspecialchars($error) ?></div></div>

<?php elseif ($selectedId && !$confirmed): ?>
<div class="card" style="border-color:#f59e0b">
  <div class="warn" style="font-weight:700;font-size:15px;margin-bottom:10px">⚠️ Suppression irréversible — vérifiez la liste</div>
  <div style="margin-bottom:14px;font-size:14px">
    RNCP : <strong><?= htmlspecialchars($selected['rncp_code'] ?? '') ?></strong> — <?= htmlspecialchars($selected['title'] ?? '') ?>
  </div>

  <?php if ($quizDetails): ?>
  <table>
    <thead><tr><th>#</th><th>Titre du quiz</th><th>Questions</th><th>Tentatives</th></tr></thead>
    <tbody>
    <?php foreach ($quizDetails as $q): ?>
    <tr>
      <td class="nb"><?= $q['id'] ?></td>
      <td><?= htmlspecialchars($q['title']) ?></td>
      <td><span class="badge" style="background:rgba(239,68,68,.15);color:#f87171"><?= $q['nb_q'] ?></span></td>
      <td class="nb"><?= $q['nb_a'] ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div style="margin-top:10px;font-size:12px;color:#64748b"><?= count($quizDetails) ?> quiz(zes) seront supprimés définitivement.</div>
  <form method="POST" style="margin-top:16px">
    <input type="hidden" name="rncp_id" value="<?= $selectedId ?>">
    <input type="hidden" name="confirm" value="OUI_SUPPRIMER">
    <button type="submit" class="btn btn-danger">🗑 Confirmer la suppression</button>
    <a href="cleanup_quizzes_rncp.php" class="btn btn-ghost" style="margin-left:8px">Annuler</a>
  </form>
  <?php else: ?>
  <div class="ok">✓ Aucun quiz trouvé pour ce titre RNCP.</div>
  <a href="cleanup_quizzes_rncp.php" class="btn btn-ghost" style="margin-top:12px">← Retour</a>
  <?php endif; ?>
</div>

<?php else: ?>
<div class="card">
  <div class="info">Ce script supprime uniquement les données des quiz (tables <code>quizzes</code>, <code>quiz_questions</code>, <code>quiz_options</code>, <code>quiz_attempts</code>, <code>quiz_attempt_answers</code>). Les séances, séquences et compétences ne sont pas modifiées.</div>
  <form method="POST">
    <label style="font-size:13px;color:#94a3b8;display:block;margin-bottom:4px">Titre RNCP</label>
    <select name="rncp_id" required>
      <option value="">— Choisir un titre RNCP —</option>
      <?php foreach ($allRncp as $r): ?>
      <option value="<?= $r['id'] ?>" <?= (stripos($r['rncp_code'],'NTC') !== false || stripos($r['title'],'NTC') !== false) ? 'selected' : '' ?>>
        <?= htmlspecialchars($r['rncp_code']) ?> — <?= htmlspecialchars($r['title']) ?>
      </option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-go" style="margin-top:12px">Voir l'impact →</button>
  </form>
</div>
<?php endif; ?>

<p style="color:#2d3748;font-size:12px;margin-top:40px">⚠️ Supprimez ce fichier du FTP après utilisation : <code>cleanup_quizzes_rncp.php</code></p>
</body>
</html>
