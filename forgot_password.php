<?php
require_once __DIR__ . '/_session.php';
require_once __DIR__ . '/_sendEmail.php';
startAppSession();

if (empty($_SESSION['password_reset_csrf'])) {
    $_SESSION['password_reset_csrf'] = bin2hex(random_bytes(32));
}

$conn->query('CREATE TABLE IF NOT EXISTS `password_reset_otps` (
    `user_id` INT UNSIGNED NOT NULL,
    `otp_hash` VARCHAR(255) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `last_sent_at` DATETIME NOT NULL,
    PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($_SESSION['password_reset_csrf'], $submittedToken)) {
        $error = 'Your request expired. Refresh the page and try again.';
    } elseif ($action === 'request_otp') {
        $emailInput = $_POST['email'] ?? null;
        $email = is_string($emailInput) ? trim($emailInput) : '';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid email address.';
        } else {
            $_SESSION['password_reset_email'] = $email;
            unset($_SESSION['password_reset_can_verify']);
            $userStmt = $conn->prepare('SELECT `id`, `username` FROM `users` WHERE LOWER(TRIM(`email`)) = LOWER(TRIM(?)) LIMIT 1');
            $userStmt->bind_param('s', $email);
            $userStmt->execute();
            $userStmt->bind_result($userId, $accountUsername);
            $userFound = $userStmt->fetch();
            $userStmt->close();

            if (!$userFound) {
                $error = 'Email does not exist in our database.';
            } else {
                $_SESSION['password_reset_can_verify'] = true;
                $isCoolingDown = false;
                $cooldownStmt = $conn->prepare(
                    'SELECT `last_sent_at` > DATE_SUB(NOW(), INTERVAL 60 SECOND)
                     FROM `password_reset_otps` WHERE `user_id` = ? LIMIT 1'
                );
                $cooldownStmt->bind_param('i', $userId);
                $cooldownStmt->execute();
                $cooldownStmt->bind_result($isCoolingDown);
                $cooldownStmt->fetch();
                $cooldownStmt->close();

                if ($isCoolingDown) {
                    $message = 'If an account uses that email, follow the instructions sent. If no email arrives, contact the administrator.';
                } else {
                    $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                    $otpHash = password_hash($otp, PASSWORD_DEFAULT);
                    $saveStmt = $conn->prepare(
                        'INSERT INTO `password_reset_otps` (`user_id`, `otp_hash`, `expires_at`, `attempts`, `last_sent_at`)
                         VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE), 0, NOW())
                         ON DUPLICATE KEY UPDATE `otp_hash` = VALUES(`otp_hash`),
                             `expires_at` = VALUES(`expires_at`), `attempts` = 0, `last_sent_at` = NOW()'
                    );
                    $saveStmt->bind_param('is', $userId, $otpHash);
                    $saveStmt->execute();
                    $saveStmt->close();

                    $mailResult = sendOTPEmail($email, $otp, (string) $accountUsername, 'SalesNudge Password Reset Code');
                    if (empty($mailResult['success'])) {
                        $deleteStmt = $conn->prepare('DELETE FROM `password_reset_otps` WHERE `user_id` = ?');
                        $deleteStmt->bind_param('i', $userId);
                        $deleteStmt->execute();
                        $deleteStmt->close();
                        error_log('SalesNudge password reset email failed: ' . ($mailResult['message'] ?? 'Unknown mailer error.'));
                    }
                }
                $message = 'If an account uses that email, follow the instructions sent. If no email arrives, contact the administrator.';
            }
        }
    } elseif ($action === 'reset_password') {
        $email = is_string($_SESSION['password_reset_email'] ?? null)
            ? $_SESSION['password_reset_email']
            : '';
        $otpInput = $_POST['otp'] ?? null;
        $passwordInput = $_POST['password'] ?? null;
        $confirmationInput = $_POST['password_confirmation'] ?? null;
        $otp = is_string($otpInput) ? trim($otpInput) : '';
        $newPassword = is_string($passwordInput) ? $passwordInput : '';
        $passwordConfirmation = is_string($confirmationInput) ? $confirmationInput : '';

        if ($email === '' || empty($_SESSION['password_reset_can_verify']) || !preg_match('/^\d{6}$/', $otp)) {
            $error = 'Enter the six-digit verification code.';
        } elseif (strlen($newPassword) < 8) {
            $error = 'Choose a password with at least 8 characters.';
        } elseif ($newPassword !== $passwordConfirmation) {
            $error = 'The passwords do not match.';
        } else {
            $userStmt = $conn->prepare('SELECT `id` FROM `users` WHERE LOWER(TRIM(`email`)) = LOWER(TRIM(?)) LIMIT 1');
            $userStmt->bind_param('s', $email);
            $userStmt->execute();
            $userStmt->bind_result($userId);
            $userFound = $userStmt->fetch();
            $userStmt->close();

            if (!$userFound) {
                $error = 'The code is invalid or expired. Request a new one.';
            } else {
                $otpStmt = $conn->prepare(
                    'SELECT `otp_hash`, `attempts`, `expires_at` > NOW()
                     FROM `password_reset_otps` WHERE `user_id` = ? LIMIT 1'
                );
                $otpStmt->bind_param('i', $userId);
                $otpStmt->execute();
                $otpStmt->bind_result($otpHash, $attempts, $notExpired);
                $otpFound = $otpStmt->fetch();
                $otpStmt->close();

                if (!$otpFound || !$notExpired || (int) $attempts >= 5) {
                    $error = 'The code is invalid or expired. Request a new one.';
                } elseif (!password_verify($otp, $otpHash)) {
                    $attemptStmt = $conn->prepare('UPDATE `password_reset_otps` SET `attempts` = `attempts` + 1 WHERE `user_id` = ?');
                    $attemptStmt->bind_param('i', $userId);
                    $attemptStmt->execute();
                    $attemptStmt->close();
                    $error = 'The code is invalid or expired. Request a new one.';
                } else {
                    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
                    $updateStmt = $conn->prepare('UPDATE `users` SET `password` = ? WHERE `id` = ?');
                    $updateStmt->bind_param('si', $passwordHash, $userId);
                    $updateStmt->execute();
                    $updateStmt->close();

                    $deleteStmt = $conn->prepare('DELETE FROM `password_reset_otps` WHERE `user_id` = ?');
                    $deleteStmt->bind_param('i', $userId);
                    $deleteStmt->execute();
                    $deleteStmt->close();

                    unset($_SESSION['password_reset_email'], $_SESSION['password_reset_can_verify']);
                    $message = 'Your password has been reset. You can now sign in.';
                }
            }
        }
    } else {
        $error = 'Invalid request.';
    }
}

$csrfToken = $_SESSION['password_reset_csrf'];
$resetEmail = is_string($_SESSION['password_reset_email'] ?? null)
    ? $_SESSION['password_reset_email']
    : '';
$canVerifyReset = !empty($_SESSION['password_reset_can_verify']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="styles.css">
    <title>Reset Password | Tansioco Round Table Eatery</title>
</head>
<body>
    <main class="log-container login-page">
        <div class="login-layout">
            <section class="login-brand" aria-labelledby="reset-brand-heading">
                <span class="login-brand-kicker">Account recovery</span>
                <h1 id="reset-brand-heading">Reset your<br>password</h1>
                <p>We’ll send a one-time code to the email address on your account.</p>
                <a href="login.php" class="login-home-link">Back to login <span aria-hidden="true">&rarr;</span></a>
            </section>
            <section class="card login-card" aria-labelledby="reset-heading">
                <h2 id="reset-heading" class="mb-1">Forgot password?</h2>
                <p class="text-secondary mb-4">Request a code, then choose a new password.</p>
                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <?php if ($message !== ''): ?>
                    <div class="alert alert-success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php if (strpos($message, 'reset') !== false): ?>
                        <a class="btn btn-success w-100" href="login.php">Go to login</a>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($message === '' || strpos($message, 'reset') === false): ?>
                    <form method="POST" class="mb-4">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="request_otp">
                        <div class="mb-3">
                            <label for="reset-email" class="form-label">Email</label>
                            <input type="email" class="form-control" id="reset-email" name="email" value="<?= htmlspecialchars($resetEmail, ENT_QUOTES, 'UTF-8') ?>" autocomplete="email" required>
                        </div>
                        <button type="submit" class="btn btn-outline-success w-100">Send verification code</button>
                    </form>

                    <?php if ($resetEmail !== '' && $canVerifyReset): ?>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="reset_password">
                            <p class="small text-secondary">Enter the code sent to <?= htmlspecialchars($resetEmail, ENT_QUOTES, 'UTF-8') ?>.</p>
                            <div class="mb-3">
                                <label for="reset-otp" class="form-label">Six-digit code</label>
                                <input type="text" class="form-control" id="reset-otp" name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
                            </div>
                            <div class="mb-3">
                                <label for="new-password" class="form-label">New password</label>
                                <input type="password" class="form-control" id="new-password" name="password" minlength="8" autocomplete="new-password" required>
                            </div>
                            <div class="mb-3">
                                <label for="password-confirmation" class="form-label">Confirm new password</label>
                                <input type="password" class="form-control" id="password-confirmation" name="password_confirmation" minlength="8" autocomplete="new-password" required>
                            </div>
                            <button type="submit" class="btn btn-success w-100">Reset password</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        </div>
    </main>
</body>
</html>
