<?php
$nx_auth_step = 0;
require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-start.php";
?>
<form method="post" action="/reset/" class="nx-auth-form">
	<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
	<div class="nx-auth-head">
		<h1 class="login-title">
			<?= tohtml(_("Forgot Password")) ?>
		</h1>
		<p class="nx-auth-subtitle">
			<?= tohtml($nx_auth_tr("Enter your username and email address to receive a reset code.", "Sıfırlama kodu almak için kullanıcı adınızı ve e-posta adresinizi girin.")) ?>
		</p>
	</div>
	<?php if (!empty($error)) { ?>
		<p class="error nx-auth-error"><i class="fas fa-circle-exclamation"></i><span><?= tohtml($error) ?></span></p>
	<?php } ?>
	<div class="nx-auth-field">
		<label for="username" class="form-label"><?= tohtml(_("Username")) ?></label>
		<div class="nx-input-wrap">
			<i class="fas fa-user nx-input-icon" aria-hidden="true"></i>
			<input type="text" class="form-control" name="user" id="username" autocomplete="username" required autofocus>
		</div>
	</div>
	<div class="nx-auth-field">
		<label for="email" class="form-label"><?= tohtml(_("Email")) ?></label>
		<div class="nx-input-wrap">
			<i class="fas fa-envelope nx-input-icon" aria-hidden="true"></i>
			<input type="email" class="form-control" name="email" id="email" autocomplete="email" required>
		</div>
	</div>
	<div class="nx-auth-actions">
		<button type="submit" class="button nx-auth-submit">
			<span><?= tohtml(_("Submit")) ?></span>
			<i class="fas fa-paper-plane"></i>
		</button>
		<a href="/login/?logout" class="button button-secondary nx-auth-back">
			<i class="fas fa-arrow-left"></i>
			<span><?= tohtml(_("Back")) ?></span>
		</a>
	</div>
</form>
<?php require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-end.php"; ?>
