# shellcheck shell=bash
# Sourced from the top of ~/.bashrc of the administrators' SSH accounts, also for
# "ssh panel 'command'". Writes to stderr only: stdout belongs to the command.
# Switch it off with: touch ~/.nexvia-sessiz
if [ -n "$SSH_CONNECTION" ] && [ -z "$NEXVIA_HINT" ] && [ ! -e "$HOME/.nexvia-sessiz" ]; then
	export NEXVIA_HINT=1
	case "$BASH_EXECUTION_STRING" in
		*nexvia\ * | nexvia | *sftp-server* | scp\ * | rsync\ * | git-*) ;;
		*) echo "[NexviaCP] Domain/DNS/mail/deploy işinden ÖNCE oku: 'nexvia' (rehber) | 'nexvia harita' (hangi site nerede) | 'nexvia kontrol DOMAIN'. Deploy = webhook, GitHub Actions EKLEME. Panel komutu: 'nexvia v-...'" >&2 ;;
	esac
fi
