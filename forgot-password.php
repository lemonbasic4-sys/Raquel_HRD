<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
$passwordRules = passwordPolicyRules($conn);

$portal = ($_GET['portal'] ?? '') === 'employee' ? 'employee' : 'hris';
$login = BASE_URL . ($portal === 'employee' ? '/employee/index.php' : '/index.php');
require_once __DIR__ . '/includes/employee-password-recovery.php';
$reference = $_SESSION['recovery_tickets'][$portal] ?? '';
$view = $_GET['view'] ?? ($reference ? 'ticket' : 'request');
$ticket = null;
$error = '';
if ($view === 'ticket') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verifyCsrfToken();
        $reference = strtoupper(trim((string) ($_POST['reference'] ?? '')));
    }
    if ($reference !== '') {
        ensureEmployeeRecoverySchema($conn);
        if (preg_match('/^[A-F0-9]{12}$/D', $reference)) {
            $ticket = annualQuery($conn, 'SELECT status,created_at FROM employee_password_requests WHERE reference_digest=? LIMIT 1',
                [hash('sha256', $reference)])[0] ?? null;
        }
        if ($ticket) {
            $_SESSION['recovery_tickets'][$portal] = $reference;
        } else {
            $error = 'Ticket not found. Check the reference you received.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['new_password'] ?? '');
    if ((strlen($password) > 72 || str_contains($password, "\0"))) {
        $error = 'Choose a password up to 72 bytes without null characters.';
    } elseif (($policyError = passwordPolicyError($password, $passwordRules)) !== '') {
        $error = $policyError;
    } elseif ($password !== ($_POST['confirmation'] ?? null)) {
        $error = 'The passwords do not match.';
    } elseif ($username === '' || strlen($username) > 255) {
        $error = 'Enter your login username.';
    } else {
        try {
            ensureEmployeeRecoverySchema($conn);
            $conn->begin_transaction();
            $reference = strtoupper(bin2hex(random_bytes(6)));
            $created = submitEmployeeRecovery($conn, $username, $password, $reference, $portal);
            $conn->commit();
            if ($created) {
                $_SESSION['recovery_tickets'][$portal] = $reference;
                header('Location: ?portal=' . $portal . '&view=ticket', true, 303);
                exit;
            }
            $error = 'Unable to open a ticket with these details. Check your portal and Company ID or username.';
        } catch (DomainException $exception) {
            $conn->rollback();
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            $conn->rollback();
            error_log('Password recovery request failed: ' . $exception->getMessage());
            $error = 'Unable to process the request. Please contact your IT department.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Forgot password? | Raquel Pawnshop</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css">
<style>
* { box-sizing: border-box; }
body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 1rem; background: #f5f7f4; color: #18321a; font: 1rem/1.5 system-ui, sans-serif; }
main.page-hero { width: min(100%, 26rem); margin: 0; color: white; }
@media (prefers-reduced-motion: reduce) { main.fadeup { animation: none; } }
h1 { margin-top: 0; }
input, button { width: 100%; padding: .75rem; border-radius: .5rem; font: inherit; }
input { border: 1px solid #97a696; margin: .25rem 0 1rem; }
button { background: gold; color: #18481f; border: 0; cursor: pointer; }
.password-field { position: relative; margin: .25rem 0 1rem; }
.password-field input { margin: 0; padding-right: 3rem; }
.password-field input::-ms-reveal { display: none; }
.password-eye { position: absolute; inset: 0 0 0 auto; width: 3rem; background: transparent; display: grid; place-items: center; }
.password-eye svg { width: 1.25rem; fill: none; stroke: currentColor; stroke-width: 2; }
.password-eye[aria-pressed="false"] .eye-slash { display: none; }
a { display: inline-block; margin-top: 1rem; color: white; text-decoration: underline; }
body {
    background: linear-gradient(160deg, #0f2d0d 0%, var(--green-forest, #1f5a28) 60%, var(--green-dark, #0a2109) 100%);
}
</style>
</head>
<body>
<main class="page-hero fadeup">
<h1>Forgot password?</h1>
<?php if ($error !== ''): ?><p role="alert"><?= e($error) ?></p><?php endif; ?>
<?php if ($view === 'ticket'): ?>
<h2>Check ticket</h2>
<?php if ($ticket): ?>
<p role="status">Ticket <strong><?= e($reference) ?></strong> &middot; <strong><?= e($ticket['status']) ?></strong><br>Submitted <?= e($ticket['created_at']) ?></p>
<?php if ($ticket['status'] === 'Pending'): ?>
<p>Keep this reference and give it to your System Admin during identity verification. Your new password takes effect after approval.</p>
<?php endif; ?>
<?php endif; ?>
<form method="post">
<?= csrfField() ?>
<label for="reference">Ticket reference</label>
<input id="reference" name="reference" maxlength="12" required autocomplete="off" value="<?= e($reference) ?>">
<button type="submit">Check status</button>
</form>
<a href="?portal=<?= e($portal) ?>&amp;view=request">Request a password reset</a><br>
<?php else: ?>
<a href="?portal=<?= e($portal) ?>&amp;view=ticket">Check an existing ticket</a>
<p>Enter your Company ID or <?= $portal === 'employee' ? 'Employee Portal' : 'HRIS' ?> username and choose a new password for admin approval.</p>
<form method="post">
<?= csrfField() ?>
<label for="username">Company ID or username</label>
<input id="username" name="username" autocomplete="username" maxlength="255" required>
<?php foreach (['new-password' => ['new_password', 'New password'], 'confirm-password' => ['confirmation', 'Confirm new password']] as $inputId => [$name, $label]): ?>
<label for="<?= $inputId ?>"><?= $label ?></label>
<div class="password-field">
    <input type="password" id="<?= $inputId ?>" name="<?= $name ?>" autocomplete="new-password"  maxlength="72" required>
    <button type="button" class="password-eye" aria-controls="<?= $inputId ?>" aria-label="<?= $label ?> visibility" aria-pressed="false">
        <svg viewBox="0 0 24 24" aria-hidden="true">
            <path d="M2 12Q12 -3 22 12Q12 27 2 12Z"/><circle cx="12" cy="12" r="3"/>
            <path class="eye-slash" d="M3 3l18 18"/>
        </svg>
    </button>
</div>
<?php endforeach; ?>
<p class="small">New password requires <?= e(implode(", ", array_keys($passwordRules))) ?>.</p>
<button type="submit">Request password reset</button>
</form>
<?php endif; ?>
<a href="<?= e($login) ?>">Back to login</a>
</main>
<script>
document.querySelectorAll('.password-eye').forEach(button => {
    const input = document.getElementById(button.getAttribute('aria-controls'));
    button.addEventListener('click', () => {
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        button.setAttribute('aria-pressed', String(show));
    });
});
</script>
</body>
</html>
