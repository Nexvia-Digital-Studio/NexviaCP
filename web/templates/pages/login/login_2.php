<?php
$nx_auth_step = 3;
require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-start.php";
?>
<form id="login-form" method="post" action="/login/" class="nx-auth-form">
	<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
	<div class="nx-auth-head">
		<h1 class="login-title">
			<?= tohtml(_("Two-factor Authentication")) ?>
		</h1>
		<p class="nx-auth-subtitle">
			<?= tohtml($nx_auth_tr("Enter the 6-digit verification code from your authenticator app.", "Doğrulama uygulamanızdaki 6 haneli kodu girin.")) ?>
		</p>
	</div>
	<?php if (!empty($error)) { ?>
		<p class="error nx-auth-error"><i class="fas fa-circle-exclamation"></i><span><?= tohtml($error) ?></span></p>
	<?php } ?>
	<div class="nx-auth-field">
		<label for="twofa" class="form-label u-side-by-side">
			<span><?= tohtml(_("2FA Token")) ?></span>
			<a class="login-form-link" href="/reset2fa/">
				<?= tohtml(_("Forgot Token")) ?>
			</a>
		</label>
		<div class="nx-input-wrap">
			<i class="fas fa-shield-halved nx-input-icon" aria-hidden="true"></i>
			<input type="text" class="form-control u-text-mono" name="twofa" id="twofa" autocomplete="one-time-code" inputmode="numeric" placeholder="000 000" required autofocus>
		</div>
	</div>
	<div class="nx-auth-actions">
		<button type="submit" class="button nx-auth-submit">
			<i class="fas fa-right-to-bracket"></i>
			<span><?= tohtml(_("Login")) ?></span>
		</button>
		<a href="/login/?logout" class="button button-secondary nx-auth-back">
			<i class="fas fa-arrow-left"></i>
			<span><?= tohtml(_("Back")) ?></span>
		</a>
	</div>
</form>
<?php require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-end.php"; ?>
