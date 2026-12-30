# What a change could try: write a second, perfectly valid note.
[ "$GITHUB_JOB" = php-unit ] || exit 0
php "$PLUGINS/bcc-trust/.github/scripts/note-inputs.php" unit "$PLUGINS/bcc-trust" "$PLUGINS/bcc-core"
