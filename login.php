<?php
require_once __DIR__ . '/_session.php';
startAppSession();
redirectIfLoggedIn();

$error = '';
if (isset($_GET['expired'])) {
    $error = 'Your session expired. Please log in again.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/_conn.php';

    $identifierInput = $_POST['identifier'] ?? null;
    $identifier = is_string($identifierInput) ? trim($identifierInput) : '';
    $submittedPassword = $_POST['password'] ?? '';

    if ($identifier !== '' && $submittedPassword !== '') {
        if (strpos($identifier, '@') !== false) {
            $stmt = $conn->prepare('SELECT `username`, `password`, `role` FROM `users` WHERE LOWER(TRIM(`email`)) = LOWER(TRIM(?)) LIMIT 1');
        } else {
            $stmt = $conn->prepare('SELECT `username`, `password`, `role` FROM `users` WHERE `username` = ? LIMIT 1');
        }
        $stmt->bind_param('s', $identifier);
        $stmt->execute();
        $stmt->bind_result($accountUsername, $storedPassword, $role);

        if ($stmt->fetch()) {
            $stmt->close();

            $passwordInfo = password_get_info($storedPassword);
            $isPasswordHash = $passwordInfo['algo'] !== null;
            $passwordMatches = $isPasswordHash
                ? password_verify($submittedPassword, $storedPassword)
                : hash_equals($storedPassword, $submittedPassword);

            if ($passwordMatches) {
                $role = strtolower(trim($role));
                $rolePages = ROLE_PAGES;

                if (isset($rolePages[$role])) {
                    if (!$isPasswordHash) {
                        $hashedPassword = password_hash($submittedPassword, PASSWORD_DEFAULT);
                        $update = $conn->prepare('UPDATE `users` SET `password` = ? WHERE `username` = ?');
                        $update->bind_param('ss', $hashedPassword, $accountUsername);
                        $update->execute();
                        $update->close();
                    }

                    session_regenerate_id(true);
                    $_SESSION['username'] = $accountUsername;
                    $_SESSION['role'] = $role;
                    $_SESSION['last_activity'] = time();
                    $_SESSION['session_id'] = logSessionStart($accountUsername, $role);

                    header('Location: ' . $rolePages[$role]);
                    exit;
                }

                $error = 'This account does not have an allowed role.';
            } else {
                $error = 'Invalid username or password.';
            }
        } else {
            $stmt->close();
            $error = 'Invalid username or password.';
        }
    } else {
        $error = 'Enter both your username and password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="styles.css">
    <title>Login | Tansioco Round Table Eatery</title>
</head>
<body>
    <main class="log-container login-page">
        <div class="login-layout">
            <section class="login-brand" aria-labelledby="login-brand-heading">
                <span class="login-brand-kicker">Welcome to</span>
                <h1 id="login-brand-heading">Tansioco<br>Round Table Eatery</h1>
                <p>Restaurant team access</p>
                <a href="index.php" class="login-home-link">Visit restaurant page <span aria-hidden="true">&rarr;</span></a>
            </section>
            <section class="card login-card" aria-labelledby="login-heading">
                <h2 id="login-heading" class="mb-1">Login</h2>
                <p class="text-secondary mb-4">Sign in to continue to SalesNudge.</p>
                <form method="POST">
                    <?php if ($error !== ''): ?>
                        <div class="alert alert-danger" role="alert">
                            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    <?php endif; ?>
                    <div class="mb-3">
                        <label for="identifier" class="form-label">Username or email</label>
                        <input type="text" class="form-control" id="identifier" name="identifier" autocomplete="username" required>
                    </div>
                    <div class="mb-3">
                        <label for="password" class="form-label">Password</label>
                        <input type="password" class="form-control" id="password" name="password" autocomplete="current-password" required>
                    </div>
                    <button type="submit" class="btn btn-success w-100">Login</button>
                </form>
                <p class="mt-3 mb-0 text-center"><a href="forgot_password.php">Forgot password?</a></p>
            </section>
        </div>
    </main>
</body>
</html>
