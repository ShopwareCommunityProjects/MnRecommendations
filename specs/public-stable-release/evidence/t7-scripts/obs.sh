#!/bin/sh
# obs.sh <label>: what the extension left in the database
q() { mysql -h127.0.0.1 -uroot -proot shopware -N -e "$1" 2>/dev/null; }
echo "== $1"
echo "tables: $(q "select count(*) from information_schema.tables where table_schema='shopware' and table_name like 'mn\_recommendation%'") ($(q "select group_concat(table_name order by table_name separator ' ') from information_schema.tables where table_schema='shopware' and table_name like 'mn\_recommendation%'"))"
echo "rows setup: $(q "select count(*) from mn_recommendation_setup" || echo n/a), placement_setting: $(q "select count(*) from mn_recommendation_placement_setting" || echo n/a)"
echo "system_config MnRecommendations.*: $(q "select count(*) from system_config where configuration_key like 'MnRecommendations.%'") ($(q "select group_concat(distinct configuration_key) from system_config where configuration_key like 'MnRecommendations.%'"))"
echo "migration rows: $(q "select count(*) from migration where class like 'Mn\\\\\\\\Recommendations\\\\\\\\%'")"
echo "scheduled_task mn_recommendations.*: $(q "select count(*) from scheduled_task where name like 'mn\_recommendations.%'") ($(q "select group_concat(concat(name,':',status) order by name) from scheduled_task where name like 'mn\_recommendations.%'"))"
echo "acl_role with mn_recommendation privileges: $(q "select count(*) from acl_role where privileges like '%mn\_recommendation%'")"
echo "cms_slot type mn-recommendations: $(q "select count(*) from cms_slot where type='mn-recommendations'")"
echo "plugin row: $(q "select concat('installed=',installed_at is not null,' active=',active,' version=',version) from plugin where name='MnRecommendations'")"
