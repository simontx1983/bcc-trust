case "$GITHUB_JOB" in
  php-unit|integration-mysql|integration-mariadb) echo "planted: this test fails"; exit 1 ;;
esac
