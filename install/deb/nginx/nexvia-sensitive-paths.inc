# Block repository and environment-file requests before application routing.
if ($uri ~* "(^|/)\\.(git(/|$)|env([./]|$))") {
	return 403;
}