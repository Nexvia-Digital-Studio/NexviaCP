<?php
$nx_auth_step = 0;
require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-start.php";
?>
<?php if (!empty($success)) { ?>
	<div class="nx-auth-form">
		<div class="nx-auth-head">
			<h1 class="login-title">
				<?= tohtml(_("Account Unlocked")) ?>
			</h1>
			<p class="nx-auth-subtitle">
				<?= tohtml($nx_auth_tr("Two-factor authentication is now turned off for your account. You may now proceed to log in.", "Hesabınız için iki adımlı doğrulama devre dışı bırakıldı. Artık giriş yapabilirsiniz.")) ?>
			</p>
		</div>
		<a href="/login/" class="button nx-auth-submit">
			<i class="fas fa-right-to-bracket"></i>
			<span><?= tohtml(_("Log in")) ?></span>
		</a>
	</div>
<?php } else { ?>
	<form method="post" action="/reset2fa/" class="nx-auth-form">
		<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
		<div class="nx-auth-head">
			<h1 class="login-title">
				<?= tohtml(_("Unlock Account")) ?>
			</h1>
			<p class="nx-auth-subtitle">
				<?= tohtml($nx_auth_tr("Enter your username and 2FA recovery code.", "Kullanıcı adınızı ve 2FA kurtarma kodunuzu girin.")) ?>
			</p>
		</div>
		<?php if (!empty($error)) { ?>
			<p class="error nx-auth-error"><i class="fas fa-circle-exclamation"></i><span><?= tohtml($error) ?></span></p>
		<?php } ?>
		<div class="nx-auth-field">
			<label for="user" class="form-label"><?= tohtml(_("Username")) ?></label>
			<div class="nx-input-wrap">
				<i class="fas fa-user nx-input-icon" aria-hidden="true"></i>
				<input type="text" class="form-control" name="user" id="user" autocomplete="username" required autofocus>
			</div>
		</div>
		<div class="nx-auth-field">
			<label for="twofa" class="form-label"><?= tohtml(_("2FA Reset Code")) ?></label>
			<div class="nx-input-wrap">
				<i class="fas fa-key nx-input-icon" aria-hidden="true"></i>
				<input type="text" class="form-control u-text-mono" name="twofa" id="twofa" autocomplete="off" required>
			</div>
		</div>
		<div class="nx-auth-actions">
			<button type="submit" class="button nx-auth-submit">
				<span><?= tohtml(_("Submit")) ?></span>
				<i class="fas fa-unlock"></i>
			</button>
			<a href="/login/?logout" class="button button-secondary nx-auth-back">
				<i class="fas fa-arrow-left"></i>
				<span><?= tohtml(_("Back")) ?></span>
			</a>
		</div>
	</form>
<?php } ?>
<?php require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-end.php"; ?>
