<?php
/**
 * Nettoyage des données CMDE — usage unique, admin seulement.
 * Supprime un titre RNCP et toutes ses données associées en cascade.
 */
require_once __DIR__ . '/config/config.php';
session_start();

if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    http_response_code(403);
    die('<p style="font-family:sans-serif;color:red">Accès refusé. Connectez-vous en tant qu\'administrateur.</p>');
}

$pdo = getDB();

// ── Tous les titres RNCP disponibles ──────────────────────────────────────────
$allRncp = $pdo->query("SELECT id, rncp_code, title FROM rncp_titles ORDER BY rncp_code")->fetchAll();

$selectedId = (int)($_POST['rncp_id'] ?? 0);
$confirmed  = ($_POST['confirm'] ?? '') === 'OUI_SUPPRIMER';

// ── Calcul de l'impact pour un titre sélectionné ──────────────────────────────
function getImpact(PDO $pdo, int $rncpId): array {
    $counts = [];

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM activity_types WHERE rncp_title_id=?"); $stmt->execute([$rncpId]);
    $counts['activity_types'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM competencies c JOIN activity_types at ON c.activity_type_id=at.id WHERE at.rncp_title_id=?"); $stmt->execute([$rncpId]);
    $counts['competencies'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM formations WHERE rncp_title_id=?"); $stmt->execute([$rncpId]);
    $counts['formations'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM modules m JOIN formations f ON m.formation_id=f.id WHERE f.rncp_title_id=?"); $stmt->execute([$rncpId]);
    $counts['seances'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM quizzes q JOIN formations f ON q.formation_id=f.id WHERE f.rncp_title_id=?"); $stmt->execute([$rncpId]);
    $counts['quizzes'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM case_studies cs JOIN formations f ON cs.formation_id=f.id WHERE f.rncp_title_id=?"); $stmt->execute([$rncpId]);
    $counts['case_studies'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM sequences s WHERE s.formation_id IN (SELECT id FROM formations WHERE rncp_title_id=?)"); $stmt->execute([$rncpId]);
    $counts['sequences'] = (int)$stmt->fetchColumn();

    return $counts;
}

// ── Suppression ───────────────────────────────────────────────────────────────
$deleteLog = [];
if ($selectedId && $confirmed) {
    try {
        $pdo->beginTransaction();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        // Récupérer les IDs de formations
        $formIds = $pdo->prepare("SELECT id FROM formations WHERE rncp_title_id=?");
        $formIds->execute([$selectedId]);
        $fids = array_column($formIds->fetchAll(), 'id');

        if ($fids) {
            $in = implode(',', $fids);

            // Séquences liées aux formations
            $stmt = $pdo->query("SELECT id FROM sequences WHERE formation_id IN ($in)");
            $seqIds = array_column($stmt->fetchAll(), 'id');
            $seqIn  = $seqIds ? implode(',', $seqIds) : '0';

            // Modules/séances liés aux formations
            $stmt = $pdo->query("SELECT id FROM modules WHERE formation_id IN ($in)");
            $modIds = array_column($stmt->fetchAll(), 'id');
            $modIn  = $modIds ? implode(',', $modIds) : '0';

            // Progression des séances
            $r = $pdo->exec("DELETE FROM module_progress WHERE module_id IN ($modIn)");
            $deleteLog[] = "Progressions de séances supprimées : $r";

            // Quiz
            $stmt = $pdo->query("SELECT id FROM quizzes WHERE formation_id IN ($in)");
            $qids = array_column($stmt->fetchAll(), 'id');
            if ($qids) {
                $qin = implode(',', $qids);
                $r = $pdo->exec("DELETE FROM quiz_attempt_answers WHERE attempt_id IN (SELECT id FROM quiz_attempts WHERE quiz_id IN ($qin))");
                $deleteLog[] = "Réponses quiz : $r";
                $r = $pdo->exec("DELETE FROM quiz_attempts WHERE quiz_id IN ($qin)");
                $deleteLog[] = "Tentatives quiz : $r";
                $r = $pdo->exec("DELETE FROM quiz_options WHERE question_id IN (SELECT id FROM quiz_questions WHERE quiz_id IN ($qin))");
                $deleteLog[] = "Options quiz : $r";
                $r = $pdo->exec("DELETE FROM quiz_questions WHERE quiz_id IN ($qin)");
                $deleteLog[] = "Questions quiz : $r";
                $r = $pdo->exec("DELETE FROM quizzes WHERE id IN ($qin)");
                $deleteLog[] = "Quiz : $r";
            }

            // Études de cas
            $stmt = $pdo->query("SELECT id FROM case_studies WHERE formation_id IN ($in)");
            $csids = array_column($stmt->fetchAll(), 'id');
            if ($csids) {
                $csin = implode(',', $csids);
                $r = $pdo->exec("DELETE FROM case_study_submissions WHERE case_study_id IN ($csin)");
                $deleteLog[] = "Soumissions études de cas : $r";
                $r = $pdo->exec("DELETE FROM case_studies WHERE id IN ($csin)");
                $deleteLog[] = "Études de cas : $r";
            }

            $r = $pdo->exec("DELETE FROM modules WHERE formation_id IN ($in)");
            $deleteLog[] = "Séances : $r";
            $r = $pdo->exec("DELETE FROM sequences WHERE formation_id IN ($in)");
            $deleteLog[] = "Séquences : $r";
            $r = $pdo->exec("DELETE FROM enrollments WHERE formation_id IN ($in)");
            $deleteLog[] = "Inscriptions : $r";
            $r = $pdo->exec("DELETE FROM formations WHERE rncp_title_id = $selectedId");
            $deleteLog[] = "Formations : $r";
        }

        // Compétences et activités types (cascade depuis RNCP)
        $stmt = $pdo->prepare("SELECT id FROM activity_types WHERE rncp_title_id=?"); $stmt->execute([$selectedId]);
        $atIds = array_column($stmt->fetchAll(), 'id');
        if ($atIds) {
            $atin = implode(',', $atIds);
            // Séquences orphelines liées aux compétences de ce RNCP
            $pdo->exec("UPDATE sequences SET competency_id = NULL WHERE competency_id IN (SELECT id FROM competencies WHERE activity_type_id IN ($atin))");
            $r = $pdo->exec("DELETE FROM competencies WHERE activity_type_id IN ($atin)");
            $deleteLog[] = "Compétences : $r";
        }
        $r = $pdo->exec("DELETE FROM activity_types WHERE rncp_title_id = $selectedId");
        $deleteLog[] = "Activités types : $r";
        $r = $pdo->exec("DELETE FROM rncp_titles WHERE id = $selectedId");
        $deleteLog[] = "Titre RNCP : $r";

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $pdo->commit();
        $success = true;
    } catch (Exception $e) {
        $pdo->rollBack();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $error = $e->getMessage();
        $success = false;
    }
}

$impact = ($selectedId && !$confirmed) ? getImpact($pdo, $selectedId) : [];
$selected = null;
foreach ($allRncp as $r) { if ($r['id'] === $selectedId) { $selected = $r; break; } }
?>
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"><title>Nettoyage CMDE</title>
<style>
body{font-family:system-ui,sans-serif;max-width:720px;margin:40px auto;padding:0 20px;background:#0f0f14;color:#e2e8f0}
h1{color:#f87171}h2{color:#94a3b8;font-size:15px;margin:20px 0 10px}
.card{background:#1e1e2e;border-radius:10px;padding:20px;margin:14px 0;border:1px solid #2d2d3d}
.ok{color:#34d399}.err{color:#f87171}.warn{color:#f59e0b}
select,input{background:#2d2d3d;border:1px solid #3f3f5a;border-radius:6px;color:#e2e8f0;padding:8px 12px;font-size:14px;width:100%;box-sizing:border-box;margin:6px 0}
.btn{display:inline-flex;align-items:center;gap:6px;padding:9px 18px;border-radius:7px;border:none;font-size:14px;font-weight:600;cursor:pointer;text-decoration:none;margin-top:10px}
.btn-danger{background:#ef4444;color:white}.btn-ghost{background:#2d2d3d;color:#94a3b8}
table{width:100%;border-collapse:collapse;font-size:13px}td,th{padding:6px 10px;border-bottom:1px solid #2d2d3d}th{color:#64748b;font-weight:500;text-align:left}
.badge{display:inline-block;padding:2px 8px;border-radius:20px;font-size:11px;font-weight:700}
</style>
</head>
<body>
<h1>🗑 Nettoyage données RNCP</h1>

<?php if (!empty($success)): ?>
<div class="card" style="border-color:#34d399">
  <div class="ok" style="font-size:16px;font-weight:700;margin-bottom:12px">✅ Suppression terminée</div>
  <?php foreach ($deleteLog as $l): ?><div style="font-size:13px;color:#94a3b8">— <?= e($l) ?></div><?php endforeach; ?>
  <a href="<?= url('admin/rncp/index.php') ?>" class="btn" style="background:#334155;color:#e2e8f0;margin-top:16px">← Retour admin</a>
</div>

<?php elseif (!empty($error)): ?>
<div class="card" style="border-color:#ef4444"><div class="err">❌ Erreur : <?= e($error) ?></div></div>

<?php elseif ($selectedId && !$confirmed && !empty($impact)): ?>
<!-- Confirmation avant suppression -->
<div class="card" style="border-color:#f59e0b">
  <div class="warn" style="font-weight:700;font-size:15px;margin-bottom:12px">⚠️ Suppression irréversible — vérifiez l'impact</div>
  <div style="margin-bottom:14px">
    <strong><?= e($selected['rncp_code']) ?></strong> — <?= e($selected['title']) ?>
  </div>
  <table>
    <?php foreach ([
      'formations' => 'Formations','sequences' => 'Séquences','seances' => 'Séances',
      'quizzes' => 'Quiz','case_studies' => 'Études de cas',
      'activity_types' => 'Activités types','competencies' => 'Compétences'
    ] as $k => $l): ?>
    <tr><td><?= $l ?></td><td><span class="badge" style="background:<?= $impact[$k] > 0 ? 'rgba(239,68,68,.2)' : 'rgba(52,211,153,.1)' ?>;color:<?= $impact[$k] > 0 ? '#f87171' : '#34d399' ?>"><?= $impact[$k] ?></span></td></tr>
    <?php endforeach; ?>
  </table>
  <form method="POST" style="margin-top:16px">
    <input type="hidden" name="rncp_id" value="<?= $selectedId ?>">
    <input type="hidden" name="confirm" value="OUI_SUPPRIMER">
    <button type="submit" class="btn btn-danger">🗑 Confirmer la suppression définitive</button>
    <a href="cleanup_cmde.php" class="btn btn-ghost" style="margin-left:8px">Annuler</a>
  </form>
</div>

<?php else: ?>
<!-- Sélection du titre RNCP à supprimer -->
<div class="card">
  <h2>Sélectionnez le titre RNCP à supprimer</h2>
  <form method="POST">
    <select name="rncp_id" required>
      <option value="">— Choisir un titre RNCP —</option>
      <?php foreach ($allRncp as $r): ?>
      <option value="<?= $r['id'] ?>" <?= (stripos($r['rncp_code'],'CMDE') !== false || stripos($r['title'],'CMDE') !== false) ? 'selected' : '' ?>>
        <?= e($r['rncp_code']) ?> — <?= e($r['title']) ?>
      </option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn" style="background:#f59e0b;color:#1e1e2e">Voir l'impact →</button>
  </form>
</div>
<?php endif; ?>

<p style="color:#3f4a5a;font-size:12px;margin-top:30px">⚠️ Supprimez ce fichier du FTP après utilisation : <code>cleanup_cmde.php</code></p>
</body>
</html>
