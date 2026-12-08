export default function registerNexviaUserCard() {
	if (!window.Alpine) return;

	window.Alpine.data('nexviaUserCard', (csrfToken) => ({
		token: csrfToken || '',
		targetUser: '',
		loading: false,
		error: '',
		card: null,
		activeTab: 'mail',
		panelNewPass: '',
		savingPanelPass: false,
		sendResetEmail: false,
		lastPanelPass: '',
		mailPasswords: {},
		mailSaving: {},

		async openUserCard(username) {
			this.targetUser = username;
			this.loading = true;
			this.error = '';
			this.card = null;
			this.panelNewPass = '';
			this.lastPanelPass = '';
			this.sendResetEmail = false;
			this.mailPasswords = {};
			this.mailSaving = {};

			const dialog = this.$refs.userCardDialog;
			if (dialog && !dialog.open) {
				dialog.showModal();
			}

			try {
				const url = `/list/user/?ajax=user_overview&user=${encodeURIComponent(username)}&token=${encodeURIComponent(this.token)}`;
				const res = await fetch(url, { credentials: 'same-origin' });
				const data = await res.json();
				if (!res.ok || !data.ok) {
					throw new Error(data.error || 'Kullanıcı bilgileri yüklenemedi.');
				}
				this.card = data;
				if (data.mail_accounts && data.mail_accounts.length > 0) {
					this.activeTab = 'mail';
				} else if (data.web_domains && data.web_domains.length > 0) {
					this.activeTab = 'web';
				} else {
					this.activeTab = 'db';
				}
			} catch (err) {
				this.error = err?.message || 'Bağlantı hatası oluştu.';
			} finally {
				this.loading = false;
			}
		},

		generateStrongPass(length = 14) {
			const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
			const lower = 'abcdefghijkmnopqrstuvwxyz';
			const digits = '23456789';
			const symbols = '!@#$%*_-';
			const all = upper + lower + digits + symbols;
			const rand = (chars) => {
				const buf = new Uint32Array(1);
				window.crypto.getRandomValues(buf);
				return chars[buf[0] % chars.length];
			};
			const parts = [rand(upper), rand(upper), rand(lower), rand(lower), rand(digits), rand(digits), rand(symbols)];
			while (parts.length < length) {
				parts.push(rand(all));
			}
			for (let i = parts.length - 1; i > 0; i--) {
				const buf = new Uint32Array(1);
				window.crypto.getRandomValues(buf);
				const j = buf[0] % (i + 1);
				[parts[i], parts[j]] = [parts[j], parts[i]];
			}
			return parts.join('');
		},

		async resetPanelPassword() {
			if (!this.card) return;
			const pass = (this.panelNewPass || '').trim() || this.generateStrongPass();
			this.panelNewPass = pass;
			this.savingPanelPass = true;
			try {
				const body = new URLSearchParams({
					ajax: 'reset_user_password',
					token: this.token,
					user: this.card.user.username,
					password: pass,
					send_email: this.sendResetEmail ? '1' : '',
				});
				const res = await fetch('/list/user/', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString(),
				});
				const data = await res.json();
				if (!res.ok || !data.ok) {
					throw new Error(data.error || 'Şifre güncellenemedi.');
				}
				this.lastPanelPass = data.password;
				this.panelNewPass = '';
				const msg = data.emailed
					? 'Panel şifresi güncellendi ve müşteriye e-posta gönderildi.'
					: 'Panel şifresi güncellendi. Aşağıdan kopyalayabilirsiniz.';
				window.nexviaToast?.(msg, 'success');
			} catch (err) {
				window.nexviaToast?.(err?.message || 'Şifre sıfırlama hatası.', 'error');
			} finally {
				this.savingPanelPass = false;
			}
		},

		async resetMailPassword(mailItem) {
			if (!this.card || !mailItem) return;
			const pass = this.generateStrongPass(14);
			this.mailSaving = { ...this.mailSaving, [mailItem.email]: true };
			try {
				const body = new URLSearchParams({
					ajax: 'reset_mail_password',
					token: this.token,
					user: this.card.user.username,
					domain: mailItem.domain,
					account: mailItem.account,
					password: pass,
				});
				const res = await fetch('/list/user/', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString(),
				});
				const data = await res.json();
				if (!res.ok || !data.ok) {
					throw new Error(data.error || 'Mail şifresi sıfırlanamadı.');
				}
				this.mailPasswords = { ...this.mailPasswords, [mailItem.email]: data.password };
				window.nexviaToast?.(`${mailItem.email} şifresi güncellendi.`, 'success');
			} catch (err) {
				window.nexviaToast?.(err?.message || 'Mail şifresi sıfırlama hatası.', 'error');
			} finally {
				this.mailSaving = { ...this.mailSaving, [mailItem.email]: false };
			}
		},

		async copyText(text, label = 'Bilgi') {
			try {
				await navigator.clipboard.writeText(String(text));
				window.nexviaToast?.(`${label} panoya kopyalandı.`, 'success');
			} catch {
				const ta = document.createElement('textarea');
				ta.value = String(text);
				ta.style.position = 'fixed';
				ta.style.opacity = '0';
				document.body.appendChild(ta);
				ta.select();
				document.execCommand('copy');
				ta.remove();
				window.nexviaToast?.(`${label} panoya kopyalandı.`, 'success');
			}
		},

		copyMailBundle(m) {
			const passLine = this.mailPasswords[m.email]
				? `\nŞifre: ${this.mailPasswords[m.email]}`
				: '';
			const text =
				`E-posta: ${m.email}${passLine}\n` +
				`Webmail: ${m.webmail_url}\n` +
				`Gelen Sunucu (IMAP SSL): ${m.smtp_host} (Port 993)\n` +
				`Giden Sunucu (SMTP TLS/SSL): ${m.smtp_host} (Port 587 / 465)`;
			this.copyText(text, `${m.email} bağlantı bilgileri`);
		},

		copyCustomerSummary() {
			if (!this.card) return;
			const u = this.card.user;
			const lines = [
				`=== ${u.name || u.username} — Kontrol Paneli & Erişim Bilgileri ===`,
				`Panel Adresi: ${this.card.panel_url}`,
				`Kullanıcı Adı: ${u.username}`,
			];
			if (this.lastPanelPass) {
				lines.push(`Panel Şifresi: ${this.lastPanelPass}`);
			}
			if (u.email) {
				lines.push(`İletişim E-postası: ${u.email}`);
			}
			if (this.card.web_domains.length > 0) {
				lines.push('', '--- Web Siteleri ---');
				for (const w of this.card.web_domains) {
					lines.push(`• ${(w.ssl ? 'https://' : 'http://') + w.domain}`);
				}
			}
			if (this.card.mail_accounts.length > 0) {
				lines.push('', '--- Kurumsal E-posta Hesapları ---');
				for (const m of this.card.mail_accounts) {
					const mp = this.mailPasswords[m.email] ? ` | Yeni Şifre: ${this.mailPasswords[m.email]}` : '';
					lines.push(`• ${m.email}${mp} (Webmail: https://webmail.${m.domain} | SMTP/IMAP: ${m.smtp_host} 587/993)`);
				}
			}
			this.copyText(lines.join('\n'), 'Müşteri teslim özeti');
		},
	}));
}
