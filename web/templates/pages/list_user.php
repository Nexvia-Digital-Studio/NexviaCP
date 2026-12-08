<!-- Begin toolbar -->
<div class="toolbar">
	<div class="toolbar-inner">
		<div class="toolbar-buttons">
			<a href="/add/user/" class="button button-secondary js-button-create">
				<i class="fas fa-circle-plus icon-green"></i><?= tohtml( _("Add User")) ?>
			</a>
			<a href="/list/package/" class="button button-secondary">
				<i class="fas fa-box-open icon-orange"></i><?= tohtml( _("Packages")) ?>
			</a>
		</div>
		<div class="toolbar-right">
			<div class="toolbar-sorting">
				<button class="toolbar-sorting-toggle js-toggle-sorting-menu" type="button" title="<?= tohtml( _("Sort items")) ?>">
					<?= tohtml( _("Sort by")) ?>:
					<span class="u-text-bold">
						<?php if ($_SESSION['userSortOrder'] === 'name') { $label = _('Name'); } else { $label = _('Date'); } ?>
						<?= tohtml($label) ?> <i class="fas fa-arrow-down-a-z"></i>
					</span>
				</button>
				<ul class="toolbar-sorting-menu js-sorting-menu u-hidden">
					<li data-entity="sort-bandwidth" data-sort-as-int="1">
						<span class="name"><?= tohtml( _("Bandwidth")) ?> <i class="fas fa-arrow-down-a-z"></i></span><span class="up"><i class="fas fa-arrow-up-a-z"></i></span>
					</li>
					<li data-entity="sort-date" data-sort-as-int="1">
						<span class="name <?php if ($_SESSION['userSortOrder'] === 'date') { echo 'active'; } ?>"><?= tohtml( _("Date")) ?> <i class="fas fa-arrow-down-a-z"></i></span><span class="up"><i class="fas fa-arrow-up-a-z"></i></span>
					</li>
					<li data-entity="sort-disk" data-sort-as-int="1">
						<span class="name"><?= tohtml( _("Disk")) ?> <i class="fas fa-arrow-down-a-z"></i></span><span class="up"><i class="fas fa-arrow-up-a-z"></i></span>
					</li>
					<li data-entity="sort-package">
						<span class="name"><?= tohtml( _("Package")) ?> <i class="fas fa-arrow-down-a-z"></i></span><span class="up"><i class="fas fa-arrow-up-a-z"></i></span>
					</li>
					<li data-entity="sort-name">
						<span class="name <?php if ($_SESSION['userSortOrder'] === 'name') { echo 'active'; } ?>"><?= tohtml( _("Name")) ?> <i class="fas fa-arrow-down-a-z"></i></span><span class="up"><i class="fas fa-arrow-up-a-z"></i></span>
					</li>
				</ul>
				<form x-data x-bind="BulkEdit" action="/bulk/user/" method="post">
					<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
					<select class="form-select" name="action">
						<option value=""><?= tohtml( _("Apply to selected")) ?></option>
						<option value="rebuild"><?= tohtml( _("Rebuild All")) ?></option>
						<option value="rebuild user"><?= tohtml( _("Rebuild User Profile")) ?></option>
						<option value="rebuild web"><?= tohtml( _("Rebuild Web Domains")) ?></option>
						<option value="rebuild dns"><?= tohtml( _("Rebuild DNS Zones")) ?></option>
						<option value="rebuild mail"><?= tohtml( _("Rebuild Mail Domains")) ?></option>
						<option value="rebuild db"><?= tohtml( _("Rebuild Databases")) ?></option>
						<option value="rebuild cron"><?= tohtml( _("Rebuild Cron Jobs")) ?></option>
						<option value="update counters"><?= tohtml( _("Update Usage Counters")) ?></option>
						<option value="suspend"><?= tohtml( _("Suspend")) ?></option>
						<option value="unsuspend"><?= tohtml( _("Unsuspend")) ?></option>
						<option value="delete"><?= tohtml( _("Delete")) ?></option>
					</select>
					<button type="submit" class="toolbar-input-submit" title="<?= tohtml( _("Apply to selected")) ?>">
						<i class="fas fa-arrow-right"></i>
					</button>
				</form>
			</div>
			<div class="toolbar-search">
				<form action="/search/" method="get">
					<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
					<input type="search" class="form-control js-search-input" name="q" value="<?= tohtml($_GET['q'] ?? '') ?>" title="<?= tohtml( _("Search")) ?>">
					<button type="submit" class="toolbar-input-submit" title="<?= tohtml( _("Search")) ?>">
						<i class="fas fa-magnifying-glass"></i>
					</button>
				</form>
			</div>
		</div>
	</div>
</div>
<!-- End toolbar -->

<div class="container" x-data="nexviaUserCard('<?= tohtml($_SESSION["token"]) ?>')">

	<h1 class="u-text-center u-hide-desktop u-mt20 u-pr30 u-mb20 u-pl30"><?= tohtml( _("Users")) ?></h1>

	<div class="units-table js-units-container">
		<div class="units-table-header">
			<div class="units-table-cell">
				<input type="checkbox" class="js-toggle-all-checkbox" title="<?= tohtml( _("Select all")) ?>">
			</div>
			<div class="units-table-cell"><?= tohtml( _("Name")) ?></div>
			<div class="units-table-cell"></div>
			<div class="units-table-cell u-text-center"><?= tohtml( _("Package")) ?></div>
			<div class="units-table-cell u-text-center"><?= tohtml( _("IPs")) ?></div>
			<div class="units-table-cell u-text-center">
				<i class="fas fa-hard-drive" title="<?= tohtml( _("Disk")) ?>"></i>
				<span class="u-hidden-visually"><?= tohtml( _("Disk")) ?></span>
			</div>
			<div class="units-table-cell u-text-center">
				<i class="fas fa-right-left" title="<?= tohtml( _("Bandwidth")) ?>"></i>
				<span class="u-hidden-visually"><?= tohtml( _("Bandwidth")) ?></span>
			</div>
			<div class="units-table-cell compact u-text-center">
				<i class="fas fa-earth-americas" title="<?= tohtml( _("Web Domains")) ?>"></i>
				<span class="u-hidden-visually"><?= tohtml( _("Web Domains")) ?></span>
			</div>
			<?php if (isset($_SESSION["DNS_SYSTEM"]) && !empty($_SESSION["DNS_SYSTEM"]) && $_SESSION["DNS_SYSTEM"] !== "no") { ?>
			<div class="units-table-cell compact u-text-center">
				<i class="fas fa-book-atlas" title="<?= tohtml( _("DNS Zones")) ?>"></i>
				<span class="u-hidden-visually"><?= tohtml( _("DNS Zones")) ?></span>
			</div>
			<?php } ?>
			<div class="units-table-cell compact u-text-center">
				<i class="fas fa-envelopes-bulk" title="<?= tohtml( _("Mail Domains")) ?>"></i>
				<span class="u-hidden-visually"><?= tohtml( _("Mail Domains")) ?></span>
			</div>
			<div class="units-table-cell compact u-text-center">
				<i class="fas fa-database" title="<?= tohtml( _("Databases")) ?>"></i>
				<span class="u-hidden-visually"><?= tohtml( _("Databases")) ?></span>
			</div>
			<div class="units-table-cell compact u-text-center">
				<i class="fas fa-file-zipper" title="<?= tohtml( _("Backups")) ?>"></i>
				<span class="u-hidden-visually"><?= tohtml( _("Backups")) ?></span>
			</div>
		</div>

		<!-- Begin user list item loop -->
		<?php
			foreach ($data as $key => $value) {
				++$i;
				if ($data[$key]['SUSPENDED'] == 'yes') {
					$status = 'suspended';
					$spnd_action = 'unsuspend';
					$spnd_action_title = _('Unsuspend');
					$spnd_icon = 'fa-play';
					$spnd_icon_class = 'icon-green';
					$spnd_confirmation = _('Are you sure you want to unsuspend user %s?');
				} else {
					$status = 'active';
					$spnd_action = 'suspend';
					$spnd_action_title = _('Suspend');
					$spnd_icon = 'fa-pause';
					$spnd_icon_class = 'icon-highlight';
					$spnd_confirmation = _('Are you sure you want to suspend user %s?');
				}
			?>
			<div class="units-table-row <?php if ($status == 'suspended') echo 'disabled'; ?> js-unit <?php if (($_SESSION['POLICY_SYSTEM_HIDE_ADMIN'] === 'yes') && ($_SESSION['user'] !== $_SESSION['ROOT_USER']) && ($key === 'admin')) { echo 'u-hidden'; } ?>"
				data-sort-date="<?= tohtml(strtotime($data[$key]['DATE'].' '.$data[$key]['TIME'])) ?>"
				data-sort-name="<?= tohtml(strtolower($key)) ?>"
				data-sort-package="<?= tohtml(strtolower($data[$key]['PACKAGE'])) ?>"
				data-sort-bandwidth="<?= tohtml($data[$key]["U_BANDWIDTH"]) ?>"
				data-sort-disk="<?= tohtml($data[$key]["U_DISK"]) ?>">
				<div class="units-table-cell">
					<div>
						<input id="check<?= tohtml($i) ?>" class="js-unit-checkbox" type="checkbox" title="<?= tohtml( _("Select")) ?>" name="user[]" value="<?= tohtml($key) ?>">
						<label for="check<?= tohtml($i) ?>" class="u-hide-desktop"><?= tohtml( _("Select")) ?></label>
					</div>
				</div>
				<div class="units-table-cell units-table-heading-cell">
					<span class="u-hide-desktop u-text-bold"><?= tohtml( _("Name")) ?>:</span>
					<?php if ($key == $user_plain) { ?>
						<a href="/edit/user/?<?= tohtml(http_build_query(["user" => $key, "token" => $_SESSION["token"]])) ?>" title="<?= tohtml( _("Edit User")) ?>">
							<span class="u-text-bold">
								<?= tohtml($key) ?>
							</span>
							(<?= tohtml($data[$key]["NAME"]) ?>)
						</a>
					<?php } else { ?>
						<a href="/login/?<?= tohtml(http_build_query(["loginas" => $key, "token" => $_SESSION["token"]])) ?>" title="<?= tohtml( _("Log in as")) ?> <?= tohtml($key) ?>">
							<span class="u-text-bold">
								<?= tohtml($key) ?>
							</span>
							(<?= tohtml($data[$key]["NAME"]) ?>)
						</a>
					<?php } ?>
					<p class="u-max-width200 u-text-truncate">
						<span class="u-hide-desktop u-text-bold"><?= tohtml( _("Email")) ?>:</span>
						<span title="<?= tohtml($data[$key]["CONTACT"]) ?>"><?= tohtml($data[$key]["CONTACT"]) ?></span>
					</p>
				</div>
				<div class="units-table-cell">
					<ul class="units-table-row-actions">
						<?php if ($key == $user_plain) { ?>
							<li class="units-table-row-action">
								<i class="fas fa-user-check" title="<?= tohtml($key) ?> (<?= tohtml($data[$key]["NAME"]) ?>)"></i>
								<span class="u-hide-desktop"><?= tohtml($key) ?> (<?= tohtml($data[$key]["NAME"]) ?>)</span>
							</li>
						<?php } else { ?>
							<li class="units-table-row-action">
								<a
									class="units-table-row-action-link"
									href="/login/?<?= tohtml(http_build_query(["loginas" => $key, "token" => $_SESSION["token"]])) ?>"
									title="<?= tohtml( _("Log in as")) ?> <?= tohtml($key) ?>"
								>
									<i class="fas fa-right-to-bracket icon-green"></i>
									<span class="u-hide-desktop"><?= tohtml( _("Log in as")) ?> <?= tohtml($key) ?></span>
								</a>
							</li>
						<?php } ?>
						<?php if ($_SESSION["userContext"] === "admin") { ?>
							<li class="units-table-row-action" data-key-action="js">
								<button
									type="button"
									class="units-table-row-action-link nx-icon-btn"
									x-on:click="openUserCard('<?= tohtml($key) ?>')"
									title="<?= tohtml((($_SESSION['language'] ?? '') === 'tr' || ($_SESSION['LANGUAGE'] ?? '') === 'tr') ? 'Kullanıcı Bilgileri, Mailler & Şifre Sıfırlama' : 'User Credentials, Mail & Password Reset') ?>"
								>
									<i class="fas fa-id-card icon-blue"></i>
									<span class="u-hide-desktop"><?= tohtml((($_SESSION['language'] ?? '') === 'tr' || ($_SESSION['LANGUAGE'] ?? '') === 'tr') ? 'Bilgiler & Erişim' : 'Access Card') ?></span>
								</button>
							</li>
						<?php } ?>
						<?php if (!($_SESSION["userContext"] === "admin" && $key == $_SESSION['ROOT_USER'] && $_SESSION["user"] != $_SESSION['ROOT_USER'])) { ?>
							<li class="units-table-row-action shortcut-enter" data-key-action="href">
								<a
									class="units-table-row-action-link"
									href="/edit/user/?<?= tohtml(http_build_query(["user" => $key, "token" => $_SESSION["token"]])) ?>"
									title="<?= tohtml( _("Edit User")) ?>"
								>
									<i class="fas fa-pencil icon-orange"></i>
									<span class="u-hide-desktop"><?= tohtml( _("Edit User")) ?></span>
								</a>
							</li>
						<?php } ?>
						<?php if (!($key == $_SESSION['ROOT_USER'] || $key == $user_plain)) { ?>
							<li class="units-table-row-action shortcut-s" data-key-action="js">
								<a
									class="units-table-row-action-link data-controls js-confirm-action"
									href="/<?= tohtml($spnd_action) ?>/user/?<?= tohtml(http_build_query(["user" => $key, "token" => $_SESSION["token"]])) ?>"
									title="<?= tohtml($spnd_action_title) ?>"
									data-confirm-title="<?= tohtml($spnd_action_title) ?>"
									data-confirm-message="<?= tohtml(sprintf($spnd_confirmation, $key)) ?>"
								>
									<i class="fas <?= tohtml($spnd_icon) ?> <?= tohtml($spnd_icon_class) ?>"></i>
									<span class="u-hide-desktop"><?= tohtml($spnd_action_title) ?></span>
								</a>
							</li>
							<li class="units-table-row-action shortcut-delete" data-key-action="js">
								<a
									class="units-table-row-action-link data-controls js-confirm-action"
									href="/delete/user/?<?= tohtml(http_build_query(["user" => $key, "token" => $_SESSION["token"]])) ?>"
									title="<?= tohtml( _("Delete")) ?>"
									data-confirm-title="<?= tohtml( _("Delete")) ?>"
									data-confirm-message="<?= tohtml(sprintf(_("Are you sure you want to delete user %s?"), $key)) ?>"
								>
									<i class="fas fa-trash icon-red"></i>
									<span class="u-hide-desktop"><?= tohtml( _("Delete")) ?></span>
								</a>
							</li>
						<?php } ?>
					</ul>
				</div>
				<div class="units-table-cell u-text-bold u-text-center-desktop">
					<span class="u-hide-desktop"><?= tohtml( _("Package")) ?>:</span>
					<?php if ($data[$key]["PACKAGE"] === "system") { ?>
						<?= tohtml($data[$key]["PACKAGE"]) ?>
					<?php } else { ?>
						<a href="/edit/package/?<?= tohtml(http_build_query(["package" => $data[$key]["PACKAGE"], "token" => $_SESSION["token"]])) ?>" title="<?= tohtml( _("Edit Package")) ?>">
							<?= tohtml($data[$key]["PACKAGE"]) ?>
						</a>
					<?php } ?>
				</div>
				<div class="units-table-cell u-text-center-desktop">
					<span class="u-hide-desktop u-text-bold"><?= tohtml( _("IPs")) ?>:</span>
					<?= tohtml($data[$key]["IP_OWNED"]) ?>
				</div>
				<div class="units-table-cell u-text-center-desktop u-text-no-wrap">
					<span class="u-hide-desktop u-text-bold"><?= tohtml( _("Disk")) ?>:</span>
					<span class="u-text-bold">
						<?= tohtml(humanize_usage_size($data[$key]["U_DISK"], 1)) ?>
					</span>
					<span class="u-text-small">
						<?= tohtml(humanize_usage_measure($data[$key]["U_DISK"])) ?>
					</span> /
					<span class="u-text-bold">
						<?= tohtml(humanize_usage_size($data[$key]["DISK_QUOTA"], 1)) ?>
					</span>
					<span class="u-text-small">
						<?= tohtml(humanize_usage_measure($data[$key]["DISK_QUOTA"])) ?>
					</span>
				</div>
				<div class="units-table-cell u-text-center-desktop u-text-no-wrap">
					<span class="u-hide-desktop u-text-bold"><?= tohtml( _("Bandwidth")) ?>:</span>
					<span class="u-text-bold">
						<?= tohtml(humanize_usage_size($data[$key]["U_BANDWIDTH"], 1)) ?>
					</span>
					<span class="u-text-small">
						<?= tohtml(humanize_usage_measure($data[$key]["U_BANDWIDTH"])) ?>
					</span> /
					<span class="u-text-bold">
						<?= tohtml(humanize_usage_size($data[$key]["BANDWIDTH"], 1)) ?>
					</span>
					<span class="u-text-small">
						<?= tohtml(humanize_usage_measure($data[$key]["BANDWIDTH"])) ?>
					</span>
				</div>
				<div class="units-table-cell compact u-text-center-desktop">
					<span class="u-hide-desktop u-text-bold"><?= tohtml( _("Web Domains")) ?>:</span>
					<span class="units-table-badge">
						<?= tohtml($data[$key]["U_WEB_DOMAINS"]) ?>
					</span>
				</div>
				<?php if (isset($_SESSION["DNS_SYSTEM"]) && !empty($_SESSION["DNS_SYSTEM"]) && $_SESSION["DNS_SYSTEM"] !== "no") { ?>
				<div class="units-table-cell compact u-text-center-desktop">
					<span class="u-hide-desktop u-text-bold"><?= tohtml( _("DNS Zones")) ?>:</span>
					<span class="units-table-badge">
						<?= tohtml($data[$key]["U_DNS_DOMAINS"]) ?>
					</span>
				</div>
				<?php } ?>
				<div class="units-table-cell compact u-text-center-desktop">
					<span class="u-hide-desktop u-text-bold"><?= tohtml( _("Mail Domains")) ?>:</span>
					<span class="units-table-badge">
						<?= tohtml($data[$key]["U_MAIL_DOMAINS"]) ?>
					</span>
				</div>
				<div class="units-table-cell compact u-text-center-desktop">
					<span class="u-hide-desktop u-text-bold"><?= tohtml( _("Databases")) ?>:</span>
					<span class="units-table-badge">
						<?= tohtml($data[$key]["U_DATABASES"]) ?>
					</span>
				</div>
				<div class="units-table-cell compact u-text-center-desktop">
					<span class="u-hide-desktop u-text-bold"><?= tohtml( _("Backups")) ?>:</span>
					<span class="units-table-badge">
						<?= tohtml($data[$key]["U_BACKUPS"]) ?>
					</span>
				</div>
			</div>
		<?php } ?>
	</div>

	<div class="units-table-footer">
		<p>
			<?php printf(ngettext("%d user account", "%d user accounts", $i), $i); ?>
		</p>
	</div>

	<?php if ($_SESSION["userContext"] === "admin") {
		$uc_tr = (($_SESSION['language'] ?? '') === 'tr' || ($_SESSION['LANGUAGE'] ?? '') === 'tr');
	?>
	<!-- Admin User Credentials & Access Card Dialog -->
	<dialog
		x-ref="userCardDialog"
		class="nx-dialog nx-user-card-dialog"
		x-on:click="if ($event.target === $el) $el.close()"
	>
		<div class="nx-dialog-header">
			<div class="nx-dialog-title-wrap">
				<div class="nx-dialog-avatar">
					<i class="fas fa-id-card"></i>
				</div>
				<div>
					<h2 class="nx-dialog-title" x-text="card ? (card.user.username + (card.user.name ? ' · ' + card.user.name : '')) : targetUser"></h2>
					<p class="nx-dialog-subtitle" x-text="card ? (card.user.email || '—') : '<?= tohtml($uc_tr ? 'Yükleniyor...' : 'Loading...') ?>'"></p>
				</div>
			</div>
			<div class="nx-dialog-header-actions">
				<template x-if="card">
					<span
						class="nx-pill"
						:class="card.user.suspended ? 'nx-pill-danger' : 'nx-pill-success'"
						x-text="card.user.suspended ? '<?= tohtml($uc_tr ? 'Askıda' : 'Suspended') ?>' : '<?= tohtml($uc_tr ? 'Aktif' : 'Active') ?>'"
					></span>
				</template>
				<button type="button" class="nx-dialog-close" x-on:click="$refs.userCardDialog.close()" title="<?= tohtml(_('Close')) ?>">
					<i class="fas fa-xmark"></i>
				</button>
			</div>
		</div>

		<div class="nx-dialog-body">
			<template x-if="loading">
				<div class="nx-dialog-loading">
					<i class="fas fa-circle-notch fa-spin"></i>
					<span><?= tohtml($uc_tr ? 'Kullanıcı bilgileri, siteler, mailler ve veritabanları yükleniyor...' : 'Loading user profile, sites, mail accounts and databases...') ?></span>
				</div>
			</template>

			<template x-if="!loading && error">
				<div class="nx-inline-alert nx-inline-alert-danger">
					<i class="fas fa-triangle-exclamation"></i>
					<span x-text="error"></span>
				</div>
			</template>

			<template x-if="!loading && card">
				<div class="nx-uc-stack">
					<!-- KPI Strip -->
					<div class="nx-uc-kpis">
						<div class="nx-uc-kpi">
							<span class="nx-uc-kpi-label"><?= tohtml($uc_tr ? 'Paket' : 'Package') ?></span>
							<strong class="nx-uc-kpi-val" x-text="card.user.package || 'default'"></strong>
						</div>
						<div class="nx-uc-kpi">
							<span class="nx-uc-kpi-label"><?= tohtml($uc_tr ? 'Disk' : 'Disk') ?></span>
							<strong class="nx-uc-kpi-val" x-text="card.user.disk_used + ' / ' + card.user.disk_quota"></strong>
						</div>
						<div class="nx-uc-kpi">
							<span class="nx-uc-kpi-label"><?= tohtml($uc_tr ? 'Trafik' : 'Bandwidth') ?></span>
							<strong class="nx-uc-kpi-val" x-text="card.user.bw_used + ' / ' + card.user.bw_quota"></strong>
						</div>
						<div class="nx-uc-kpi">
							<span class="nx-uc-kpi-label"><?= tohtml($uc_tr ? 'Güvenlik' : 'Security') ?></span>
							<strong class="nx-uc-kpi-val" x-text="(card.user.twofa ? '2FA ✓' : '2FA —') + ' · ' + card.user.shell"></strong>
						</div>
					</div>

					<!-- Panel Login & Instant Password Reset -->
					<section class="nx-uc-section">
						<div class="nx-uc-section-head">
							<h3><i class="fas fa-key icon-blue"></i> <?= tohtml($uc_tr ? 'Panel Giriş Bilgileri & Anında Şifre Sıfırlama' : 'Panel Access & Instant Password Reset') ?></h3>
							<button type="button" class="button button-secondary button-small" x-on:click="copyCustomerSummary()">
								<i class="fas fa-copy icon-teal"></i> <?= tohtml($uc_tr ? 'Müşteriye Teslim Metnini Kopyala' : 'Copy Customer Summary') ?>
							</button>
						</div>

						<div class="nx-uc-grid-2">
							<div>
								<label class="form-label u-mb5"><?= tohtml($uc_tr ? 'Panel Adresi' : 'Panel URL') ?></label>
								<div class="clipboard">
									<input type="text" class="form-control clipboard-input" :value="card.panel_url" readonly>
									<button type="button" class="clipboard-button" x-on:click="copyText(card.panel_url, 'Panel URL')" title="<?= tohtml(_('Copy')) ?>">
										<i class="fas fa-copy"></i>
									</button>
								</div>
							</div>
							<div>
								<label class="form-label u-mb5"><?= tohtml($uc_tr ? 'Kullanıcı Adı' : 'Username') ?></label>
								<div class="clipboard">
									<input type="text" class="form-control clipboard-input" :value="card.user.username" readonly>
									<button type="button" class="clipboard-button" x-on:click="copyText(card.user.username, 'Kullanıcı Adı')" title="<?= tohtml(_('Copy')) ?>">
										<i class="fas fa-copy"></i>
									</button>
								</div>
							</div>
						</div>

						<div class="nx-uc-pass-box" x-show="card.can_reset_password">
							<div class="nx-uc-pass-hint">
								<i class="fas fa-shield-halved icon-teal"></i>
								<span><?= tohtml($uc_tr ? 'Güvenlik gereği mevcut şifre tek yönlü şifreli (hash) tutulur ve geri okunamaz. Müşteriye yeni şifre vermek için aşağıdan tek tıkla üretip sıfırlayabilirsiniz:' : 'Passwords are stored as one-way hashes for security. Generate and apply a fresh password below to share with the customer:') ?></span>
							</div>
							<div class="nx-uc-pass-row">
								<input
									type="text"
									class="form-control"
									x-model="panelNewPass"
									placeholder="<?= tohtml($uc_tr ? 'Yeni panel şifresi (veya ↻ ile üret)' : 'New panel password (or click ↻)') ?>"
								>
								<button type="button" class="button button-secondary" x-on:click="panelNewPass = generateStrongPass()" title="<?= tohtml($uc_tr ? 'Güçlü Şifre Üret' : 'Generate Strong Password') ?>">
									<i class="fas fa-arrows-rotate icon-green"></i>
								</button>
								<button type="button" class="button" :disabled="savingPanelPass" x-on:click="resetPanelPassword()">
									<i class="fas" :class="savingPanelPass ? 'fa-circle-notch fa-spin' : 'fa-floppy-disk'"></i>
									<span x-text="savingPanelPass ? '<?= tohtml($uc_tr ? 'Kaydediliyor...' : 'Saving...') ?>' : '<?= tohtml($uc_tr ? 'Şifreyi Sıfırla' : 'Reset Password') ?>'"></span>
								</button>
							</div>
							<label class="nx-uc-checkbox" x-show="card.user.email">
								<input type="checkbox" x-model="sendResetEmail">
								<span><?= tohtml($uc_tr ? 'Yeni giriş bilgilerini müşterinin iletişim adresine e-posta ile de gönder' : 'Also email the new login details to the user contact email') ?> (<strong x-text="card.user.email"></strong>)</span>
							</label>
							<template x-if="lastPanelPass">
								<div class="nx-uc-pass-result">
									<div>
										<strong><?= tohtml($uc_tr ? 'Güncellenen Panel Şifresi:' : 'Updated Panel Password:') ?></strong>
										<code x-text="lastPanelPass"></code>
									</div>
									<div style="display:flex; gap:6px;">
										<button type="button" class="button button-secondary button-small" x-on:click="copyText(lastPanelPass, 'Yeni Şifre')">
											<i class="fas fa-copy"></i> <?= tohtml($uc_tr ? 'Şifreyi Kopyala' : 'Copy') ?>
										</button>
										<button type="button" class="button button-small" x-on:click="copyCustomerSummary()">
											<i class="fas fa-paper-plane"></i> <?= tohtml($uc_tr ? 'Hazır Mesajı Kopyala' : 'Copy Full Message') ?>
										</button>
									</div>
								</div>
							</template>
						</div>
					</section>

					<!-- Tabs for Web / Mail / DB -->
					<div class="nx-uc-tabs">
						<button type="button" class="nx-uc-tab" :class="activeTab === 'mail' && 'active'" x-on:click="activeTab = 'mail'">
							<i class="fas fa-envelope"></i>
							<span><?= tohtml($uc_tr ? 'Mail Hesapları' : 'Mail Accounts') ?></span>
							<span class="nx-uc-count" x-text="card.mail_accounts.length"></span>
						</button>
						<button type="button" class="nx-uc-tab" :class="activeTab === 'web' && 'active'" x-on:click="activeTab = 'web'">
							<i class="fas fa-earth-americas"></i>
							<span><?= tohtml($uc_tr ? 'Web Siteleri' : 'Web Domains') ?></span>
							<span class="nx-uc-count" x-text="card.web_domains.length"></span>
						</button>
						<button type="button" class="nx-uc-tab" :class="activeTab === 'db' && 'active'" x-on:click="activeTab = 'db'">
							<i class="fas fa-database"></i>
							<span><?= tohtml($uc_tr ? 'Veritabanları' : 'Databases') ?></span>
							<span class="nx-uc-count" x-text="card.databases.length"></span>
						</button>
					</div>

					<!-- Tab: Mail Accounts -->
					<div x-show="activeTab === 'mail'" class="nx-uc-list">
						<template x-if="card.mail_accounts.length === 0">
							<p class="nx-uc-empty"><?= tohtml($uc_tr ? 'Bu kullanıcıya ait mail hesabı bulunmuyor.' : 'No mail accounts for this user.') ?></p>
						</template>
						<template x-for="m in card.mail_accounts" :key="m.email">
							<div class="nx-uc-item">
								<div class="nx-uc-item-main">
									<div class="nx-uc-item-title">
										<strong x-text="m.email"></strong>
										<span class="nx-pill nx-pill-muted" x-text="'SMTP: ' + m.smtp_host + ':587 · IMAP: 993'"></span>
									</div>
									<template x-if="mailPasswords[m.email]">
										<div class="nx-uc-mail-newpass">
											<span><?= tohtml($uc_tr ? 'Yeni Şifre:' : 'New Password:') ?></span>
											<code x-text="mailPasswords[m.email]"></code>
											<button type="button" class="nx-mini-btn" x-on:click="copyText(mailPasswords[m.email], m.email + ' şifresi')"><i class="fas fa-copy"></i></button>
										</div>
									</template>
								</div>
								<div class="nx-uc-item-actions">
									<button type="button" class="button button-secondary button-small" x-on:click="copyMailBundle(m)" title="<?= tohtml($uc_tr ? 'Mail & SMTP bilgilerini kopyala' : 'Copy mail & SMTP details') ?>">
										<i class="fas fa-copy"></i>
									</button>
									<button type="button" class="button button-secondary button-small" x-on:click="resetMailPassword(m)" :disabled="mailSaving[m.email]" title="<?= tohtml($uc_tr ? 'Yeni mail şifresi üret ve uygula' : 'Generate & reset mail password') ?>">
										<i class="fas" :class="mailSaving[m.email] ? 'fa-circle-notch fa-spin' : 'fa-key icon-orange'"></i>
										<span><?= tohtml($uc_tr ? 'Şifre Sıfırla' : 'Reset') ?></span>
									</button>
									<a class="button button-secondary button-small" :href="m.webmail_url" target="_blank" rel="noopener" title="Webmail">
										<i class="fas fa-envelope-open-text icon-maroon"></i>
									</a>
								</div>
							</div>
						</template>
					</div>

					<!-- Tab: Web Domains -->
					<div x-show="activeTab === 'web'" class="nx-uc-list">
						<template x-if="card.web_domains.length === 0">
							<p class="nx-uc-empty"><?= tohtml($uc_tr ? 'Bu kullanıcıya ait web sitesi bulunmuyor.' : 'No web domains for this user.') ?></p>
						</template>
						<template x-for="w in card.web_domains" :key="w.domain">
							<div class="nx-uc-item">
								<div class="nx-uc-item-main">
									<div class="nx-uc-item-title">
										<strong x-text="w.domain"></strong>
										<span class="nx-pill" :class="w.ssl ? 'nx-pill-success' : 'nx-pill-muted'" x-text="w.ssl ? 'HTTPS / SSL' : 'HTTP'"></span>
										<span class="nx-pill nx-pill-muted" x-text="w.tpl"></span>
									</div>
								</div>
								<div class="nx-uc-item-actions">
									<button type="button" class="button button-secondary button-small" x-on:click="copyText((w.ssl ? 'https://' : 'http://') + w.domain, w.domain)">
										<i class="fas fa-copy"></i>
									</button>
									<a class="button button-secondary button-small" :href="(w.ssl ? 'https://' : 'http://') + w.domain" target="_blank" rel="noopener">
										<i class="fas fa-arrow-up-right-from-square icon-blue"></i>
									</a>
								</div>
							</div>
						</template>
					</div>

					<!-- Tab: Databases -->
					<div x-show="activeTab === 'db'" class="nx-uc-list">
						<template x-if="card.databases.length === 0">
							<p class="nx-uc-empty"><?= tohtml($uc_tr ? 'Bu kullanıcıya ait veritabanı bulunmuyor.' : 'No databases for this user.') ?></p>
						</template>
						<template x-for="db in card.databases" :key="db.database">
							<div class="nx-uc-item">
								<div class="nx-uc-item-main">
									<div class="nx-uc-item-title">
										<strong x-text="db.database"></strong>
										<span class="nx-pill nx-pill-muted" x-text="db.type + ' · user: ' + db.dbuser"></span>
									</div>
								</div>
								<div class="nx-uc-item-actions">
									<button type="button" class="button button-secondary button-small" x-on:click="copyText('DB: ' + db.database + '\nUser: ' + db.dbuser + '\nHost: ' + db.host, db.database)">
										<i class="fas fa-copy"></i>
									</button>
								</div>
							</div>
						</template>
					</div>
				</div>
			</template>
		</div>

		<div class="nx-dialog-footer" x-show="card">
			<div style="display:flex; gap:8px; flex-wrap:wrap;">
				<a
					class="button button-secondary button-small"
					x-show="card && card.user.username !== '<?= tohtml($user_plain) ?>'"
					:href="card ? ('/login/?loginas=' + encodeURIComponent(card.user.username) + '&token=' + encodeURIComponent(token)) : '#'"
				>
					<i class="fas fa-right-to-bracket icon-green"></i> <?= tohtml($uc_tr ? 'Kullanıcı Olarak Gir' : 'Log in as User') ?>
				</a>
				<a
					class="button button-secondary button-small"
					:href="card ? ('/edit/user/?user=' + encodeURIComponent(card.user.username) + '&token=' + encodeURIComponent(token)) : '#'"
				>
					<i class="fas fa-pencil icon-orange"></i> <?= tohtml($uc_tr ? 'Profili Düzenle' : 'Edit User') ?>
				</a>
			</div>
			<button type="button" class="button button-secondary button-small" x-on:click="$refs.userCardDialog.close()">
				<?= tohtml(_('Close')) ?>
			</button>
		</div>
	</dialog>
	<?php } ?>

</div>
