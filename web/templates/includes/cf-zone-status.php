<?php if ($cf_zone_status && !empty($cf_zone_status["success"])) { 
	$is_active = ($cf_zone_status["zone_status"] ?? "") === "active";
	$is_delegated = !empty($cf_zone_status["is_delegated"]);
?>
	<?php if ($is_delegated) { ?>
		<div class="alert alert-success u-mb15" style="display: flex; align-items: center; gap: 10px; padding: 10px 14px;">
			<i class="fas fa-circle-check fa-lg" style="color: #16a34a;"></i>
			<div><strong>DNS Doğru Bağlı:</strong> Domain nameserver kayıtlarınız Cloudflare ile başarıyla eşleşti ve aktif.</div>
		</div>
	<?php } else { ?>
		<div class="alert alert-warning u-mb15" style="padding: 12px 14px;">
			<div style="display: flex; align-items: flex-start; gap: 10px;">
				<i class="fas fa-triangle-exclamation fa-lg u-mt5" style="color: #d97706;"></i>
				<div>
					<strong style="font-size: 14px;">Nameserver (NS) Yönlendirmesi Bekleniyor</strong>
					<p style="margin: 4px 0 0 0; font-size: 13px; line-height: 1.5;">
						Domain kayıt firmanızın (GoDaddy, Namecheap, Natro, İHS vb.) yönetim paneline girip <strong>DNS / Nameserver</strong> ayarlarını aşağıdaki 2 adresle güncelleyin:
					</p>
				</div>
			</div>
		</div>
	<?php } ?>

	<div style="display: flex; gap: 24px; flex-wrap: wrap; margin-bottom: 14px; background: #ffffff; padding: 12px 16px; border-radius: 6px; border: 1px solid #d3d3d3;">
		<div>
			<small style="color: #64748b; display: block; font-weight: 600; margin-bottom: 3px;">Zone Durumu</small>
			<?php if ($is_active) { ?>
				<span style="background: #dcfce7; color: #166534; padding: 4px 10px; border-radius: 99px; font-weight: 700; font-size: 12px;"><i class="fas fa-circle-check u-mr5"></i>Active (Aktif)</span>
			<?php } else { ?>
				<span style="background: #fef3c7; color: #92400e; padding: 4px 10px; border-radius: 99px; font-weight: 700; font-size: 12px;"><i class="fas fa-clock u-mr5"></i>Pending (Bekleniyor)</span>
			<?php } ?>
		</div>
		<div>
			<small style="color: #64748b; display: block; font-weight: 600; margin-bottom: 3px;">NS Delegasyon Durumu</small>
			<?php if ($is_delegated) { ?>
				<span style="background: #dcfce7; color: #166534; padding: 4px 10px; border-radius: 99px; font-weight: 700; font-size: 12px;"><i class="fas fa-check u-mr5"></i>Doğrulandı</span>
			<?php } else { ?>
				<span style="background: #fee2e2; color: #991b1b; padding: 4px 10px; border-radius: 99px; font-weight: 700; font-size: 12px;"><i class="fas fa-triangle-exclamation u-mr5"></i>Yönlendirilmemiş</span>
			<?php } ?>
		</div>
		<?php if (!empty($cf_zone_status["resolved_ip"])) { ?>
		<div>
			<small style="color: #64748b; display: block; font-weight: 600; margin-bottom: 3px;">Çözümlenen IP (Cloudflare Edge)</small>
			<code style="font-weight: 700; color: #1e293b;"><?= tohtml($cf_zone_status["resolved_ip"]) ?></code>
		</div>
		<?php } ?>
	</div>

	<?php if (!empty($cf_zone_status["assigned_nameservers"])) { ?>
		<div class="u-mb10">
			<label class="form-label" style="font-size: 13px; font-weight: 700; margin-bottom: 8px; display: block;">
				<i class="fas fa-server u-mr5" style="color: #ea580c;"></i>Atanan Cloudflare Nameserver (NS) Adresleri
			</label>
			<div style="display: flex; gap: 12px; flex-wrap: wrap;">
				<?php $ns_idx = 1; foreach ($cf_zone_status["assigned_nameservers"] as $ns_item) { ?>
					<div style="background: #ffffff; border: 1px solid #d3d3d3; padding: 8px 14px; border-radius: 6px; display: inline-flex; align-items: center; gap: 10px;">
						<span style="font-size: 11px; font-weight: 700; color: #c2410c; background: #ffedd5; padding: 2px 8px; border-radius: 99px;">NS <?= $ns_idx++ ?></span>
						<code style="font-size: 14px; font-weight: 700; color: #1e293b; font-family: monospace;"><?= tohtml($ns_item) ?></code>
						<button type="button" class="button button-secondary" style="padding: 3px 10px; font-size: 11px; font-weight: 600;" onclick="navigator.clipboard.writeText('<?= tohtml($ns_item) ?>'); this.innerText='Kopyalandı!'; setTimeout(() => this.innerText='Kopyala', 2000);">
							<i class="fas fa-copy u-mr5"></i>Kopyala
						</button>
					</div>
				<?php } ?>
			</div>
		</div>
	<?php } ?>

	<?php if (!empty($cf_zone_status["live_nameservers_str"])) { ?>
		<div style="margin-top: 10px; font-size: 12px; color: #64748b;">
			<strong>Dünyanın Gördüğü Mevcut NS:</strong> <code><?= tohtml($cf_zone_status["live_nameservers_str"]) ?></code>
		</div>
	<?php } ?>
<?php } else { ?>
	<p style="color: #666; margin: 0; font-size: 13px;">
		<i class="fas fa-circle-info u-mr5"></i>Cloudflare zone bulunamadı veya durumu okunamadı.
	</p>
<?php } ?>
