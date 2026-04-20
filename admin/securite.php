<?php
/**
 * securite.php — Sécurité du compte BankPlus
 * Changement de mot de passe + historique des connexions
 */
declare(strict_types=1);
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();

if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true) {
    header('Location: login.php'); exit;
}

$isAdmin  = ($_SESSION['role'] ?? '') === 'admin';
$basePath = $isAdmin ? '../' : '';
require_once __DIR__ . '/' . $basePath . 'config/connect_db.php';

$currentPage = 'securite';
$msg = $msgType = '';

$id    = $isAdmin ? (int)($_SESSION['admin_id'] ?? 0) : (int)($_SESSION['user_id'] ?? 0);
$table = $isAdmin ? 'administrateurs' : 'utilisateurs';

// ── Chargement compte ─────────────────────────────────────────
$row = $pdo->prepare("SELECT * FROM $table WHERE id=? AND deleted_at IS NULL");
$row->execute([$id]);
$account = $row->fetch(PDO::FETCH_ASSOC) ?: [];
if (!$account) { header('Location: login.php'); exit; }

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Changement de mot de passe
    if ($action === 'change_password') {
        $actuel   = $_POST['mot_de_passe_actuel'] ?? '';
        $nouveau  = $_POST['nouveau_mdp']         ?? '';
        $confirm  = $_POST['confirmer_mdp']        ?? '';

        $errors = [];
        if (!$actuel)                 $errors[] = 'Le mot de passe actuel est requis.';
        elseif (!password_verify($actuel, $account['mot_de_passe']))
                                      $errors[] = 'Mot de passe actuel incorrect.';
        if (strlen($nouveau) < 8)     $errors[] = 'Le nouveau mot de passe doit contenir au moins 8 caractères.';
        if (!preg_match('/[A-Z]/',$nouveau)) $errors[] = 'Au moins une lettre majuscule requise.';
        if (!preg_match('/[0-9]/',$nouveau)) $errors[] = 'Au moins un chiffre requis.';
        if ($nouveau !== $confirm)    $errors[] = 'Les mots de passe ne correspondent pas.';
        if ($actuel === $nouveau)     $errors[] = 'Le nouveau mot de passe doit être différent de l\'actuel.';

        if (empty($errors)) {
            $hash = password_hash($nouveau, PASSWORD_BCRYPT, ['cost' => 12]);
            $pdo->prepare("UPDATE $table SET mot_de_passe=?,updated_at=NOW() WHERE id=?")
                ->execute([$hash, $id]);
            $msg = 'Mot de passe modifié avec succès. Pensez à le noter en lieu sûr.';
            $msgType = 'success';
        } else {
            $msg = implode('<br>', $errors);
            $msgType = 'danger';
        }
    }
}

// ── Statistiques sécurité (utilisateurs) ─────────────────────
$secStats = [];
if (!$isAdmin) {
    $secStats = [
        'tentatives'  => (int)($account['tentatives_echouees'] ?? 0),
        'bloque_jusqu'=> $account['bloque_jusqu_au'] ?? null,
        'email_verifie'=> (bool)($account['email_verifie'] ?? false),
        'kyc_verifie'  => (bool)($account['kyc_verifie']   ?? false),
        'derniere_cnx' => $account['derniere_connexion']    ?? null,
    ];
}

// Force du mot de passe actuel (estimation)
function checkPasswordStrength(string $hash): array {
    // On ne peut pas analyser le hash, on retourne juste bcrypt = fort
    return ['score' => 4, 'label' => 'Bcrypt (Fort)', 'color' => 'var(--success)'];
}
$pwStrength = checkPasswordStrength($account['mot_de_passe'] ?? '');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BankPlus — Sécurité</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../layouts/style.css">
<style>
.page-grid{display:grid;grid-template-columns:1fr 420px;gap:22px;align-items:start}
@media(max-width:1199px){.page-grid{grid-template-columns:1fr}}

.panel{background:var(--bg2);border:1px solid var(--border);
  border-radius:var(--radius-lg);overflow:hidden;margin-bottom:20px}
.panel:last-child{margin-bottom:0}
.panel-hd{display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 14px;border-bottom:1px solid var(--border)}
.panel-title{font-family:var(--font-display);font-size:15px;font-weight:700}
.panel-body{padding:22px}

/* ── Score sécurité ─────────────────────────────────────────── */
.security-score{background:linear-gradient(135deg,rgba(249,115,22,.1),rgba(249,115,22,.03));
  border:1px solid var(--border-o);border-radius:var(--radius-lg);padding:24px;
  text-align:center;margin-bottom:20px}
.ss-ring{position:relative;width:110px;height:110px;margin:0 auto 16px}
.ss-svg{width:110px;height:110px;transform:rotate(-90deg)}
.ss-track{fill:none;stroke:rgba(255,255,255,.08);stroke-width:10;stroke-linecap:round}
.ss-fill {fill:none;stroke-width:10;stroke-linecap:round}
.ss-center{position:absolute;inset:0;display:flex;flex-direction:column;
  align-items:center;justify-content:center}
.ss-score{font-family:var(--font-display);font-size:28px;font-weight:800}
.ss-max{font-size:11px;color:var(--muted)}
.ss-label{font-size:13.5px;font-weight:600;margin-bottom:4px}
.ss-sub{font-size:12px;color:var(--muted)}

/* ── Checks sécurité ────────────────────────────────────────── */
.check-list{display:flex;flex-direction:column;gap:10px;margin-top:4px}
.check-item{display:flex;align-items:center;gap:12px;padding:11px 16px;
  background:rgba(255,255,255,.025);border:1px solid var(--border);border-radius:10px}
.check-ico{width:34px;height:34px;border-radius:9px;display:flex;align-items:center;
  justify-content:center;font-size:14px;flex-shrink:0}
.check-body{flex:1;min-width:0}
.check-title{font-size:13.5px;font-weight:600}
.check-sub{font-size:11.5px;color:var(--muted);margin-top:2px}
.check-status{flex-shrink:0;font-size:11px;font-weight:700;padding:3px 9px;border-radius:100px}
.cs-ok  {background:var(--success-dim);color:var(--success)}
.cs-warn{background:var(--warning-dim);color:var(--warning)}
.cs-no  {background:var(--danger-dim);color:var(--danger)}

/* ── Formulaire MDP ─────────────────────────────────────────── */
.fg{margin-bottom:18px}
.fl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.09em;
  color:var(--muted);display:block;margin-bottom:7px}
.fl span{color:var(--orange)}
.fi-wrap{position:relative}
.fi-ico{position:absolute;left:13px;top:50%;transform:translateY(-50%);
  color:rgba(255,255,255,.2);font-size:14px;pointer-events:none;transition:color var(--t)}
.fi-wrap:focus-within .fi-ico{color:var(--orange)}
.fi{width:100%;background:rgba(255,255,255,.04);border:1px solid var(--border);
  border-radius:9px;color:var(--text);font-family:var(--font-body);font-size:13.5px;
  padding:11px 44px 11px 44px;outline:none;transition:all var(--t)}
.fi:focus{border-color:var(--orange);background:rgba(249,115,22,.05);
  box-shadow:0 0 0 3px rgba(249,115,22,.1)}
.fi::placeholder{color:var(--muted)}
.pw-toggle{position:absolute;right:13px;top:50%;transform:translateY(-50%);
  background:none;border:none;color:rgba(255,255,255,.22);cursor:pointer;
  font-size:14px;transition:color var(--t);padding:3px}
.pw-toggle:hover{color:var(--orange)}

/* Force indicateur */
.pw-strength{height:4px;border-radius:2px;background:rgba(255,255,255,.07);
  margin-top:8px;overflow:hidden}
.pw-fill{height:100%;width:0;border-radius:2px;transition:all var(--t)}
.pw-hints{display:flex;gap:8px;flex-wrap:wrap;font-size:11px;
  color:var(--muted);margin-top:6px}
.pw-hints .ok{color:var(--success)}

.btn-save{display:inline-flex;align-items:center;gap:8px;padding:12px 22px;
  background:linear-gradient(135deg,var(--orange-dk),var(--orange));color:var(--bg);
  border:none;border-radius:9px;font-family:var(--font-display);
  font-size:14.5px;font-weight:700;cursor:pointer;transition:all var(--t);width:100%}
.btn-save:hover{opacity:.92;transform:translateY(-1px)}
.btn-save:active{transform:translateY(0)}

/* Messages */
.msg-banner{padding:12px 18px;border-radius:var(--radius);margin-bottom:20px;
  display:flex;align-items:flex-start;gap:10px;font-size:13.5px;font-weight:500;
  border:1px solid transparent;animation:fadeIn .3s ease}
.msg-success{background:var(--success-dim);border-color:rgba(34,197,94,.25);color:var(--success)}
.msg-danger {background:var(--danger-dim);border-color:rgba(239,68,68,.25);color:var(--danger)}
@keyframes fadeIn{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:translateY(0)}}

/* Alerte blocage */
.block-alert{background:rgba(239,68,68,.08);border:1px solid rgba(239,68,68,.25);
  border-radius:var(--radius);padding:14px 18px;
  display:flex;align-items:center;gap:12px;margin-bottom:20px}
.ba-ico{width:36px;height:36px;border-radius:9px;background:var(--danger-dim);
  color:var(--danger);display:flex;align-items:center;justify-content:center;
  font-size:16px;flex-shrink:0}
.ba-text strong{display:block;font-size:13.5px;font-weight:700;margin-bottom:2px}
.ba-text span{font-size:12.5px;color:var(--muted)}

/* Tips sécurité */
.tip-card{background:var(--bg3);border:1px solid var(--border);border-radius:10px;
  padding:14px 16px;margin-bottom:10px;display:flex;align-items:flex-start;gap:11px}
.tip-card:last-child{margin-bottom:0}
.tip-ico{width:28px;height:28px;border-radius:7px;display:flex;align-items:center;
  justify-content:center;font-size:12px;flex-shrink:0;margin-top:1px}
.tip-title{font-size:13px;font-weight:600;margin-bottom:3px}
.tip-desc{font-size:12px;color:var(--muted);line-height:1.55}
</style>
</head>
<body>
<div class="bp-layout">
<?php require_once __DIR__ . '/' . $basePath . 'layouts/sidebar.php'; ?>

<main class="bp-main">
<div class="page-body">

  <?php if ($msg): ?>
  <div class="msg-banner msg-<?= htmlspecialchars($msgType) ?>">
    <i class="fa-solid <?= $msgType==='success'?'fa-circle-check':'fa-circle-xmark' ?>"></i>
    <div><?= $msg ?></div>
  </div>
  <?php endif; ?>

  <!-- Alerte si compte bloqué -->
  <?php if (!$isAdmin && !empty($secStats['bloque_jusqu']) && strtotime($secStats['bloque_jusqu'])>time()): ?>
  <div class="block-alert">
    <div class="ba-ico"><i class="fa-solid fa-lock"></i></div>
    <div class="ba-text">
      <strong>Compte temporairement bloqué</strong>
      <span>
        Suite à <?= $secStats['tentatives'] ?> tentatives échouées.
        Accès rétabli à <?= date('H:i', strtotime($secStats['bloque_jusqu'])) ?>.
      </span>
    </div>
  </div>
  <?php endif; ?>

  <div class="page-grid">

    <!-- ── Colonne gauche : formulaire + score ───────────── -->
    <div>

      <!-- Changement de mot de passe -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">
            <i class="fa-solid fa-lock" style="color:var(--orange);margin-right:7px"></i>
            Changer le mot de passe
          </div>
        </div>
        <div class="panel-body">
          <form method="POST" id="pwForm" autocomplete="off">
            <input type="hidden" name="action" value="change_password">

            <div class="fg">
              <label class="fl" for="mdp_actuel">Mot de passe actuel <span>*</span></label>
              <div class="fi-wrap">
                <i class="fa-solid fa-lock fi-ico"></i>
                <input type="password" id="mdp_actuel" name="mot_de_passe_actuel"
                       class="fi" placeholder="••••••••••" required autocomplete="current-password">
                <button type="button" class="pw-toggle" data-target="mdp_actuel">
                  <i class="fa-regular fa-eye"></i>
                </button>
              </div>
            </div>

            <div class="fg">
              <label class="fl" for="nouveau_mdp">Nouveau mot de passe <span>*</span></label>
              <div class="fi-wrap">
                <i class="fa-solid fa-lock-open fi-ico"></i>
                <input type="password" id="nouveau_mdp" name="nouveau_mdp"
                       class="fi" placeholder="••••••••••" required
                       autocomplete="new-password" id="nouveauMdp">
                <button type="button" class="pw-toggle" data-target="nouveau_mdp">
                  <i class="fa-regular fa-eye"></i>
                </button>
              </div>
              <div class="pw-strength"><div class="pw-fill" id="pwBar"></div></div>
              <div class="pw-hints">
                <span id="ph-len"><i class="fa-solid fa-circle" style="font-size:6px"></i> 8 car.</span>
                <span id="ph-maj"><i class="fa-solid fa-circle" style="font-size:6px"></i> Majuscule</span>
                <span id="ph-num"><i class="fa-solid fa-circle" style="font-size:6px"></i> Chiffre</span>
                <span id="ph-sym"><i class="fa-solid fa-circle" style="font-size:6px"></i> Symbole</span>
              </div>
            </div>

            <div class="fg">
              <label class="fl" for="confirmer_mdp">Confirmer le mot de passe <span>*</span></label>
              <div class="fi-wrap">
                <i class="fa-solid fa-check-double fi-ico"></i>
                <input type="password" id="confirmer_mdp" name="confirmer_mdp"
                       class="fi" placeholder="••••••••••" required autocomplete="new-password">
                <button type="button" class="pw-toggle" data-target="confirmer_mdp">
                  <i class="fa-regular fa-eye"></i>
                </button>
              </div>
              <div id="pwMatch" style="font-size:11.5px;margin-top:6px;display:none"></div>
            </div>

            <button type="submit" class="btn-save">
              <i class="fa-solid fa-shield-halved"></i> Mettre à jour le mot de passe
            </button>
          </form>
        </div>
      </div>

      <!-- Score de sécurité -->
      <?php if (!$isAdmin):
        // Calcul score
        $score = 0;
        if ($secStats['email_verifie'])  $score++;
        if ($secStats['kyc_verifie'])    $score++;
        if (!$secStats['bloque_jusqu'] || strtotime($secStats['bloque_jusqu']) <= time()) $score++;
        if ($secStats['tentatives'] === 0) $score++;
        $maxScore = 4;
        $scoreColor = $score >= 4 ? 'var(--success)' : ($score >= 2 ? 'var(--warning)' : 'var(--danger)');
        $scoreLabel = $score >= 4 ? 'Excellent' : ($score >= 2 ? 'Moyen' : 'Faible');
        $circumference = 2 * M_PI * 42;
        $offset = $circumference * (1 - $score / $maxScore);
      ?>
      <div class="security-score">
        <div class="ss-ring">
          <svg class="ss-svg" viewBox="0 0 100 100">
            <circle class="ss-track" cx="50" cy="50" r="42"/>
            <circle class="ss-fill" cx="50" cy="50" r="42"
                    stroke="<?= $scoreColor ?>"
                    stroke-dasharray="<?= $circumference ?>"
                    stroke-dashoffset="<?= $offset ?>"/>
          </svg>
          <div class="ss-center">
            <div class="ss-score" style="color:<?= $scoreColor ?>"><?= $score ?></div>
            <div class="ss-max">/ <?= $maxScore ?></div>
          </div>
        </div>
        <div class="ss-label" style="color:<?= $scoreColor ?>"><?= $scoreLabel ?></div>
        <div class="ss-sub">Score de sécurité de votre compte</div>
      </div>

      <!-- Checks sécurité -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">Vérifications de sécurité</div>
        </div>
        <div style="padding:14px">
          <div class="check-list">
            <?php
            $checks = [
              [
                'fa-envelope-circle-check','var(--info-dim)','var(--info)',
                'Email vérifié',
                $secStats['email_verifie'] ? 'Vérifié' : 'Non vérifié',
                $secStats['email_verifie'],
                $secStats['email_verifie'] ? 'Votre adresse est confirmée.' : 'Cliquez sur le lien envoyé par email.',
              ],
              [
                'fa-id-card','var(--success-dim)','var(--success)',
                'KYC validé',
                $secStats['kyc_verifie'] ? 'Validé' : 'En attente',
                $secStats['kyc_verifie'],
                $secStats['kyc_verifie'] ? 'Identité vérifiée par notre équipe.' : 'Contactez le support pour valider votre KYC.',
              ],
              [
                'fa-shield-halved','var(--purple-dim)','var(--purple)',
                'Mot de passe fort',
                'Chiffrement bcrypt',
                true,
                'Votre mot de passe est stocké de façon sécurisée.',
              ],
              [
                'fa-ban','var(--warning-dim)','var(--warning)',
                'Tentatives échouées',
                $secStats['tentatives'] . '/5',
                $secStats['tentatives'] === 0,
                $secStats['tentatives'] === 0 ? 'Aucune tentative suspecte.' : $secStats['tentatives'].' tentative(s) échouée(s) récente(s).',
              ],
            ];
            foreach ($checks as [$ico,$bg,$col,$title,$status,$ok,$desc]):
            ?>
            <div class="check-item">
              <div class="check-ico" style="background:<?= $bg ?>;color:<?= $col ?>">
                <i class="fa-solid <?= $ico ?>"></i>
              </div>
              <div class="check-body">
                <div class="check-title"><?= $title ?></div>
                <div class="check-sub"><?= htmlspecialchars($desc) ?></div>
              </div>
              <span class="check-status <?= $ok?'cs-ok':'cs-warn' ?>">
                <?= htmlspecialchars($status) ?>
              </span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
      <?php endif; ?>

    </div><!-- /col gauche -->

    <!-- ── Colonne droite : conseils + infos ─────────────── -->
    <div>

      <!-- Informations compte -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">
            <i class="fa-solid fa-circle-info" style="color:var(--orange);margin-right:7px"></i>
            Informations du compte
          </div>
        </div>
        <?php
        $infoRows = $isAdmin ? [
            ['Email',         $account['email']  ?? '—'],
            ['Rôle',          ucfirst($account['role'] ?? '')],
            ['Statut',        ucfirst($account['statut'] ?? '')],
            ['Compte créé',   $account['created_at'] ? date('d/m/Y', strtotime($account['created_at'])) : '—'],
        ] : [
            ['Email',         $account['email'] ?? '—'],
            ['Téléphone',     $account['telephone'] ?? '—'],
            ['Type compte',   ucfirst($account['type_compte'] ?? '')],
            ['Statut',        ucfirst($account['statut'] ?? '')],
            ['Dernière cnx',  $account['derniere_connexion'] ? date('d/m/Y H:i', strtotime($account['derniere_connexion'])) : '—'],
            ['IP de session', $_SESSION['ip'] ?? '—'],
        ];
        foreach ($infoRows as [$k,$v]):
        ?>
        <div style="display:flex;align-items:center;padding:11px 20px;
          border-bottom:1px solid var(--border)">
          <div style="font-size:11px;font-weight:700;text-transform:uppercase;
            letter-spacing:.06em;color:var(--muted);width:130px;flex-shrink:0"><?= $k ?></div>
          <div style="font-size:13.5px"><?= htmlspecialchars($v ?: '—') ?></div>
        </div>
        <?php endforeach; ?>
        <div style="padding:0">
          <div style="display:flex;align-items:center;padding:11px 20px">
            <div style="font-size:11px;font-weight:700;text-transform:uppercase;
              letter-spacing:.06em;color:var(--muted);width:130px;flex-shrink:0">Chiffrement</div>
            <div style="display:flex;align-items:center;gap:7px">
              <span style="font-size:13.5px;font-weight:600;color:var(--success)">
                BCrypt — coût 12
              </span>
              <i class="fa-solid fa-shield-halved" style="color:var(--success);font-size:12px"></i>
            </div>
          </div>
        </div>
      </div>

      <!-- Conseils de sécurité -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">
            <i class="fa-solid fa-lightbulb" style="color:var(--orange);margin-right:7px"></i>
            Bonnes pratiques
          </div>
        </div>
        <div style="padding:16px">
          <?php
          $tips = [
            ['fa-key','var(--warning-dim)','var(--warning)',
             'Mot de passe unique',
             'Utilisez un mot de passe différent pour chaque service.'],
            ['fa-shuffle','var(--success-dim)','var(--success)',
             'Changement régulier',
             'Changez votre mot de passe tous les 3 à 6 mois.'],
            ['fa-eye-slash','var(--info-dim)','var(--info)',
             'Confidentialité',
             'Ne communiquez jamais votre mot de passe par email ou téléphone.'],
            ['fa-lock','var(--purple-dim)','var(--purple)',
             'Combinaison robuste',
             'Utilisez majuscules, minuscules, chiffres et symboles.'],
            ['fa-triangle-exclamation','var(--danger-dim)','var(--danger)',
             'Phishing',
             'BankPlus ne vous demandera jamais votre code de transfert par email.'],
          ];
          foreach ($tips as [$ico,$bg,$col,$title,$desc]):
          ?>
          <div class="tip-card">
            <div class="tip-ico" style="background:<?= $bg ?>;color:<?= $col ?>">
              <i class="fa-solid <?= $ico ?>"></i>
            </div>
            <div>
              <div class="tip-title"><?= $title ?></div>
              <div class="tip-desc"><?= $desc ?></div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Déconnexion de toutes les sessions -->
      <div class="panel">
        <div class="panel-hd">
          <div class="panel-title">
            <i class="fa-solid fa-right-from-bracket" style="color:var(--danger);margin-right:7px"></i>
            Sessions actives
          </div>
        </div>
        <div style="padding:20px">
          <p style="font-size:13.5px;color:var(--text2);line-height:1.65;margin-bottom:16px">
            Si vous pensez que votre compte a été compromis, déconnectez-vous immédiatement
            et changez votre mot de passe.
          </p>
          <a href="logout.php"
             style="display:inline-flex;align-items:center;gap:8px;padding:10px 18px;
               background:var(--danger-dim);border:1px solid rgba(239,68,68,.3);
               color:var(--danger);border-radius:9px;font-size:13.5px;font-weight:600;
               text-decoration:none;transition:all var(--t)"
             onmouseover="this.style.background='rgba(239,68,68,.2)'"
             onmouseout="this.style.background='var(--danger-dim)'">
            <i class="fa-solid fa-right-from-bracket"></i>
            Se déconnecter maintenant
          </a>
        </div>
      </div>

    </div><!-- /col droite -->
  </div><!-- /page-grid -->

</div>
</main>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
<script>
// ── Toggle affichage mots de passe ────────────────────────────
document.querySelectorAll('.pw-toggle').forEach(btn => {
  btn.addEventListener('click', () => {
    const id  = btn.dataset.target;
    const inp = document.getElementById(id);
    const ico = btn.querySelector('i');
    if (!inp) return;
    const show = inp.type === 'password';
    inp.type = show ? 'text' : 'password';
    ico.className = show ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
  });
});

// ── Indicateur de force ──────────────────────────────────────
document.getElementById('nouveau_mdp')?.addEventListener('input', function(){
  const v=this.value;
  const len=v.length>=8, maj=/[A-Z]/.test(v), num=/[0-9]/.test(v), sym=/[^A-Za-z0-9]/.test(v);
  const score=(len?1:0)+(maj?1:0)+(num?1:0)+(sym?1:0);
  const bar=document.getElementById('pwBar');
  const colors=['#EF4444','#F97316','#EAB308','#22C55E'];
  bar.style.width=(score/4*100)+'%';
  bar.style.background=colors[score-1]||'transparent';
  const upd=(id,ok)=>{const el=document.getElementById(id);if(el)el.classList.toggle('ok',ok)};
  upd('ph-len',len); upd('ph-maj',maj); upd('ph-num',num); upd('ph-sym',sym);
  checkMatch();
});

// ── Vérification correspondance ───────────────────────────────
function checkMatch(){
  const p1=document.getElementById('nouveau_mdp')?.value;
  const p2=document.getElementById('confirmer_mdp')?.value;
  const el=document.getElementById('pwMatch');
  if(!el||!p2) return;
  el.style.display='block';
  if(p1===p2){el.textContent='✓ Les mots de passe correspondent';el.style.color='var(--success)'}
  else{el.textContent='✗ Ne correspondent pas';el.style.color='var(--danger)'}
}
document.getElementById('confirmer_mdp')?.addEventListener('input', checkMatch);
</script>
</body>
</html>