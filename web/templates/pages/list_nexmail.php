<?php
// Nexmail mobil uygulaması için kopyala-yapıştır bağlantı kodu
$nx_by_owner = [];
foreach ($mailboxes as $mb) {
	$nx_by_owner[$mb["owner"]][$mb["domain"]][] = $mb;
}
ksort($nx_by_owner);
?>

<!-- Begin toolbar -->
<div class="toolbar">
	<div class="toolbar-inner">
		<div class="toolbar-buttons">
			<a href="/list/mail/" class="button button-secondary button-back js-button-back">
				<i class="fas fa-arrow-left icon-blue"></i><?= tohtml(__tr("Back to Mail", "Postaya Dön")) ?>
			</a>
		</div>
	</div>
</div>
<!-- End toolbar -->

<div class="container u-mt20">
	<div class="u-mb20">
		<h1 class="u-mb5" style="font-size: 1.4rem; font-weight: 700; display: flex; align-items: center; gap: 10px;">
			<i class="fas fa-mobile-screen-button icon-blue"></i>
			<?= tohtml(__tr("Nexmail Connection Code", "Nexmail Bağlantı Kodu")) ?>
		</h1>
		<p class="u-text-muted" style="font-size: 13px; margin: 0; max-width: 760px;">
			<?= tohtml(__tr(
				"Select mailboxes and create a one-time code. Paste the code in the Nexmail app (Accounts → Add with Code) and every selected mailbox is added automatically. Real mailbox passwords are never shared; each mailbox gets a separate Nexmail access that you can revoke here.",
				"Posta kutularını seçip tek kullanımlık bir kod oluşturun. Kodu Nexmail uygulamasında (Hesaplar → Kodla Ekle) yapıştırınca seçilen tüm posta kutuları otomatik eklenir. Gerçek posta şifreleri paylaşılmaz; her posta kutusu için buradan iptal edebileceğiniz ayrı bir Nexmail erişimi oluşturulur."
			)) ?>
		</p>
	</div>

	<?php show_alert_message($_SESSION); ?>

	<?php if (!empty($nexmail_error)) { ?>
		<div class="alert alert-danger u-mb20" role="alert">
			<i class="fas fa-triangle-exclamation"></i>
			<p><?= tohtml($nexmail_error) ?></p>
		</div>
	<?php } ?>

	<?php if (!empty($nexmail_code)) { ?>
		<div class="card u-mb20" style="padding: 20px 22px; border-radius: 10px; border: 1px solid var(--border-color, #334155);">
			<div style="font-size: 11px; text-transform: uppercase; font-weight: 700; letter-spacing: .04em;" class="u-text-muted u-mb10">
				<?= tohtml(__tr("Your code (shown only once)", "Kodunuz (yalnızca bir kez gösterilir)")) ?>
			</div>
			<div style="display: flex; flex-wrap: wrap; gap: 12px; align-items: center;">
				<code id="nx-nexmail-code" style="font-size: 1.5rem; font-weight: 700; letter-spacing: .08em; padding: 10px 14px; border-radius: 8px; background: rgba(37,99,235,.08); user-select: all;"><?= tohtml($nexmail_code["code"]) ?></code>
				<button type="button" class="button" id="nx-nexmail-copy">
					<i class="fas fa-copy"></i><span><?= tohtml(__tr("Copy", "Kopyala")) ?></span>
				</button>
			</div>
			<p class="u-text-muted u-mt10" style="font-size: 13px; margin-bottom: 0;">
				<?php
				$nx_exp = strtotime($nexmail_code["expiresAt"]);
				echo tohtml(sprintf(
					__tr("%d mailbox(es) · valid until %s · %d use(s)", "%d posta kutusu · %s tarihine kadar geçerli · %d kullanım"),
					count($nexmail_code["accounts"]),
					$nx_exp ? date("d.m.Y H:i", $nx_exp) : "-",
					(int) $nexmail_code["uses"],
				));
				?>
			</p>
			<p class="u-text-muted" style="font-size: 12px; margin: 6px 0 0;"><?= tohtml(implode(", ", $nexmail_code["accounts"])) ?></p>
		</div>
		<script>
			document.getElementById('nx-nexmail-copy').addEventListener('click', function () {
				var code = document.getElementById('nx-nexmail-code').textContent.trim();
				var btn = this;
				var done = function () { btn.querySelector('span').textContent = <?= json_encode(__tr("Copied", "Kopyalandı")) ?>; };
				if (navigator.clipboard) { navigator.clipboard.writeText(code).then(done); }
				else { var r = document.createRange(); r.selectNode(document.getElementById('nx-nexmail-code')); window.getSelection().removeAllRanges(); window.getSelection().addRange(r); document.execCommand('copy'); done(); }
			});
		</script>
	<?php } ?>

	<?php if (empty($mailboxes) && empty($nexmail_error)) { ?>
		<div class="card" style="padding: 20px;">
			<p class="u-text-muted" style="margin: 0;"><?= tohtml(__tr("You have no mailboxes yet.", "Henüz posta kutunuz yok.")) ?></p>
		</div>
	<?php } else if (!empty($mailboxes)) { ?>
		<form method="post" action="/list/nexmail/" id="nx-nexmail-form">
			<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
			<input type="hidden" name="create_code" value="1">

			<div class="card u-mb20" style="padding: 14px 18px; display: flex; flex-wrap: wrap; gap: 12px; align-items: center;">
				<input type="search" class="form-control" id="nx-nexmail-filter" placeholder="<?= tohtml(__tr("Filter mailboxes…", "Posta kutularında ara…")) ?>" style="max-width: 280px;">
				<label style="display: flex; align-items: center; gap: 6px; font-size: 13px;">
					<input type="checkbox" class="form-check-input" id="nx-nexmail-all">
					<?= tohtml(__tr("Select all visible", "Görünenlerin tümünü seç")) ?>
				</label>
				<span class="u-text-muted" style="font-size: 13px;" id="nx-nexmail-count">0</span>
				<div style="margin-left: auto; display: flex; flex-wrap: wrap; gap: 10px; align-items: center;">
					<select name="ttl" class="form-select" style="width: auto;">
						<option value="60"><?= tohtml(__tr("Valid 1 hour", "1 saat geçerli")) ?></option>
						<option value="1440" selected><?= tohtml(__tr("Valid 24 hours", "24 saat geçerli")) ?></option>
						<option value="10080"><?= tohtml(__tr("Valid 7 days", "7 gün geçerli")) ?></option>
					</select>
					<select name="uses" class="form-select" style="width: auto;">
						<option value="1" selected><?= tohtml(__tr("1 device", "1 cihaz")) ?></option>
						<option value="2"><?= tohtml(__tr("2 devices", "2 cihaz")) ?></option>
						<option value="5"><?= tohtml(__tr("5 devices", "5 cihaz")) ?></option>
					</select>
					<button type="submit" class="button button-primary">
						<i class="fas fa-key"></i><?= tohtml(__tr("Create Code", "Kod Oluştur")) ?>
					</button>
				</div>
			</div>

			<?php foreach ($nx_by_owner as $owner => $domains) { ?>
				<?php ksort($domains); ?>
				<div class="card u-mb20 nx-nexmail-owner" style="padding: 0; overflow: hidden;">
					<?php if ($nexmail_is_admin) { ?>
						<div style="padding: 10px 18px; font-weight: 700; font-size: 13px; border-bottom: 1px solid var(--border-color, #334155);">
							<i class="fas fa-user icon-dim"></i> <?= tohtml($owner) ?>
						</div>
					<?php } ?>
					<?php foreach ($domains as $domain => $list) { ?>
						<div class="nx-nexmail-domain">
							<div style="padding: 8px 18px; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em;" class="u-text-muted">
								<?= tohtml($domain) ?>
							</div>
							<?php foreach ($list as $mb) { ?>
								<div class="nx-nexmail-row" data-search="<?= tohtml(strtolower($mb["email"] . " " . $owner)) ?>" style="display: flex; align-items: center; gap: 12px; padding: 9px 18px; border-top: 1px solid var(--border-color, rgba(148,163,184,.15));">
									<input type="checkbox" class="form-check-input nx-nexmail-pick" name="emails[]" value="<?= tohtml($mb["email"]) ?>" id="nx-mb-<?= tohtml(md5($mb["email"])) ?>" <?= $mb["suspended"] ? "disabled" : "" ?>>
									<label for="nx-mb-<?= tohtml(md5($mb["email"])) ?>" style="flex: 1; margin: 0; cursor: pointer;">
										<?= tohtml($mb["email"]) ?>
										<?php if ($mb["suspended"]) { ?>
											<span class="badge" style="margin-left: 6px;"><?= tohtml(__tr("Suspended", "Askıda")) ?></span>
										<?php } ?>
									</label>
									<?php if ($mb["linked"]) { ?>
										<span style="font-size: 12px; color: #16a34a; font-weight: 600;"><i class="fas fa-mobile-screen-button"></i> <?= tohtml(__tr("Nexmail access", "Nexmail erişimi var")) ?></span>
										<button type="submit" form="nx-revoke-<?= tohtml(md5($mb["email"])) ?>" class="button button-secondary" style="padding: 4px 10px; font-size: 12px;"
											onclick="return confirm(<?= tohtml(json_encode(__tr("Revoke Nexmail access for this mailbox? Devices added with a code will stop syncing.", "Bu posta kutusunun Nexmail erişimi iptal edilsin mi? Kodla eklenen cihazlar artık eşitlenmez."))) ?>);">
											<i class="fas fa-ban icon-red"></i><?= tohtml(__tr("Revoke", "İptal Et")) ?>
										</button>
									<?php } ?>
								</div>
							<?php } ?>
						</div>
					<?php } ?>
				</div>
			<?php } ?>
		</form>

		<?php foreach ($mailboxes as $mb) { if (!$mb["linked"]) continue; ?>
			<form method="post" action="/list/nexmail/" id="nx-revoke-<?= tohtml(md5($mb["email"])) ?>" style="display: none;">
				<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
				<input type="hidden" name="revoke_email" value="<?= tohtml($mb["email"]) ?>">
			</form>
		<?php } ?>

		<script>
			(function () {
				var filter = document.getElementById('nx-nexmail-filter');
				var all = document.getElementById('nx-nexmail-all');
				var count = document.getElementById('nx-nexmail-count');
				var rows = Array.prototype.slice.call(document.querySelectorAll('.nx-nexmail-row'));
				var label = <?= json_encode(__tr("%d selected", "%d seçili")) ?>;
				function update() {
					var n = document.querySelectorAll('.nx-nexmail-pick:checked').length;
					count.textContent = label.replace('%d', n);
				}
				filter.addEventListener('input', function () {
					var q = filter.value.trim().toLowerCase();
					rows.forEach(function (r) { r.style.display = !q || r.dataset.search.indexOf(q) !== -1 ? '' : 'none'; });
				});
				all.addEventListener('change', function () {
					rows.forEach(function (r) {
						var cb = r.querySelector('.nx-nexmail-pick');
						if (r.style.display !== 'none' && !cb.disabled) cb.checked = all.checked;
					});
					update();
				});
				document.addEventListener('change', function (e) { if (e.target.classList.contains('nx-nexmail-pick')) update(); });
				update();
			})();
		</script>
	<?php } ?>
</div>
