<?php
$nx_auth_step = 1;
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
	<button type="submit" class="button nx-auth-submit">
		<span><?= tohtml(_("Next")) ?></span>
		<i class="fas fa-arrow-right"></i>
	</button>
</form>
<?php require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-end.php"; ?>
