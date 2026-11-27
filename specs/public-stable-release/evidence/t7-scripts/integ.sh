#!/bin/sh
# usage: [ESINDEX=1] [MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1] integ.sh <label> [extra phpunit args]
# inside the test shop container, as www-data; seed, baselines required, JUnit to /tmp/t7/<label>.xml
label=$1; shift
cd /var/www/html && bin/console cache:clear -q
php custom/plugins/MnRecommendations/tests/ci/seed.php /var/www/html > /tmp/t7/seed.env || { echo seed failed; exit 1; }
set -a; . /tmp/t7/seed.env; set +a
[ "${ESINDEX:-0}" = 1 ] && { bin/console es:index --no-queue -q || exit 1; }
export MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1
cd custom/plugins/MnRecommendations
/var/www/html/vendor/bin/phpunit --testsuite integration --display-skipped --display-incomplete --log-junit /tmp/t7/$label.xml "$@" > /tmp/t7/$label.log 2>&1
echo "phpunit exit=$?"
tail -6 /tmp/t7/$label.log
