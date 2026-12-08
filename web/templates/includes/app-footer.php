<footer class="app-footer">
	<div class="container">
		<p>
			<a href="https://github.com/Nexvia-Digital-Studio/NexviaCP" class="app-footer-link" target="_blank" rel="noopener">
				Nexvia Control Panel
			</a>
			v<?= tohtml(defined("NEXVIA_VERSION") ? NEXVIA_VERSION : ($_SESSION["VERSION"] ?? "")) ?>
		</p>
	</div>
</footer>

