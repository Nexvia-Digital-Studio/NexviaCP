<?php
$nx_auth_step = 0;
require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-start.php";
?>
<form id="login-form" method="post" action="/login/" class="nx-auth-form">
	<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
	<div class="nx-auth-head">
		<h1 class="login-title">
			<?= tohtml($nx_auth_tr("Sign in to your account", "Hesabınıza giriş yapın")) ?>
		</h1>
		<p class="nx-auth-subtitle">
			<?= tohtml(sprintf(_("Welcome to %s"), $_SESSION["APP_NAME"])) ?>
		</p>
	</div>
	<?php if (!empty($error)) { ?>
		<p class="error nx-auth-error"><i class="fas fa-circle-exclamation"></i><span><?= tohtml($error) ?></span></p>
	<?php } ?>
	<div class="nx-auth-field">
		<label for="username" class="form-label"><?= tohtml(_("Username")) ?></label>
		<div class="nx-input-wrap">
			<i class="fas fa-user nx-input-icon" aria-hidden="true"></i>
			<input type="text" class="form-control" name="user" id="username" autocomplete="username" placeholder="<?= tohtml($nx_auth_tr("Enter your username", "Kullanıcı adınızı girin")) ?>" required autofocus>
		</div>
	</div>
	<div class="nx-auth-field">
		<label for="password" class="form-label u-side-by-side">
			<span><?= tohtml(_("Password")) ?></span>
			<?php if (($_SESSION["POLICY_SYSTEM_PASSWORD_RESET"] ?? "") !== "no") { ?>
				<a class="login-form-link" href="/reset/">
					<?= tohtml(_("Forgot Password")) ?>
				</a>
			<?php } ?>
		</label>
		<div class="nx-input-wrap has-trailing">
			<i class="fas fa-lock nx-input-icon" aria-hidden="true"></i>
			<input type="password" class="form-control" name="password" id="password" autocomplete="current-password" placeholder="••••••••" required>
			<button type="button" class="nx-input-trailing" data-toggle-password="password" aria-label="<?= tohtml($nx_auth_tr("Show password", "Parolayı göster")) ?>">
				<i class="fas fa-eye"></i>
			</button>
		</div>
	</div>
	<button type="submit" class="button nx-auth-submit">
		<i class="fas fa-right-to-bracket"></i>
		<span><?= tohtml(_("Login")) ?></span>
	</button>
</form>
<?php require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-end.php"; ?>
