#=========================================================================#
# Static site built by the deploy engine                                             #
# DO NOT MODIFY THIS FILE! CHANGES WILL BE LOST WHEN REBUILDING DOMAINS   #
# https://hestiacp.com/docs/server-administration/web-templates.html      #
#=========================================================================#

server {
	listen      %ip%:%proxy_port%;
	server_name %domain_idn% %alias_idn%;
	root        %docroot%;
	index       index.html;
	access_log  /var/log/%web_system%/domains/%domain%.log main;
	access_log  /var/log/%web_system%/domains/%domain%.bytes bytes;
	error_log   /var/log/%web_system%/domains/%domain%.error.log error;

	include %home%/%user%/conf/web/%domain%/nginx.forcessl.conf*;

	location ~ /\.(?!well-known\/) {
		deny all;
		return 404;
	}

	location ~* \.(sql|bak|old|log|ini|env|sqlite|db)$ {
		deny all;
		return 404;
	}

	error_page 404 /404.html;

	location / {
		# "about" finds about.html (Next.js export, Astro) before the directory.
		try_files $uri $uri.html $uri/ =404;
	}

	# Hashed file names never change their content.
	location ~* "^/(?:_next/static|_astro|assets)/.+[.-][A-Za-z0-9_-]{8,}\.\w+$" {
		expires max;
		try_files $uri =404;
	}

	# Browsers ask again (ETag), so a new deploy is visible at once.
	location ~* \.(?:css|js|mjs|woff2?|png|jpe?g|webp|avif|gif|svg|ico)$ {
		expires -1;
		try_files $uri =404;
	}

	location /error/ {
		alias %home%/%user%/web/%domain%/document_errors/;
	}

	location /vstats/ {
		alias   %home%/%user%/web/%domain%/stats/;
		include %home%/%user%/web/%domain%/stats/auth.conf*;
	}

	include %home%/%user%/conf/web/%domain%/nginx.conf_*;
}
