<?php
$nx_auth_step = 2;
require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-start.php";
?>
<form id="login-form" method="post" action="/login/" class="nx-auth-form">
	<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
	<div class="nx-auth-head">
		<div class="nx-auth-user-chip">
			<span class="nx-auth-user-dot"><?= tohtml(strtoupper(substr((string) ($_SESSION["login"]["username"] ?? "U"), 0, 1))) ?></span>
			<span><?= tohtml($_SESSION["login"]["username"]) ?></span>
		</div>
		<h1 class="login-title">
			<?= tohtml(_("Welcome")) ?> <?= tohtml($_SESSION["login"]["username"]) ?>!
		</h1>
		<p class="nx-auth-subtitle">
			<?= tohtml($nx_auth_tr("Enter your password to continue.", "Devam etmek için parolanızı girin.")) ?>
		</p>
	</div>
	<?php if (!empty($error)) { ?>
		<p class="error nx-auth-error"><i class="fas fa-circle-exclamation"></i><span><?= tohtml($error) ?></span></p>
	<?php } ?>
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
			<input type="password" class="form-control" name="password" id="password" autocomplete="current-password" placeholder="••••••••" required autofocus>
			<button type="button" class="nx-input-trailing" data-toggle-password="password" aria-label="<?= tohtml($nx_auth_tr("Show password", "Parolayı göster")) ?>">
				<i class="fas fa-eye"></i>
			</button>
		</div>
	</div>
	<div class="nx-auth-actions">
		<button type="submit" class="button nx-auth-submit">
			<i class="fas fa-right-to-bracket"></i>
			<span><?= tohtml(_("Login")) ?></span>
		</button>
		<a href="/login/?<?= tohtml(http_build_query(["logout" => "true"])) ?>" class="button button-secondary nx-auth-back">
			<i class="fas fa-arrow-left"></i>
			<span><?= tohtml(_("Back")) ?></span>
		</a>
	</div>
</form>
<?php require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-end.php"; ?>
