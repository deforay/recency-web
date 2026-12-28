-- 1.0.1: the app no longer sends viral load requests to InteLIS.
DELETE FROM `global_config` WHERE `global_name` = 'recency_to_vlsm_sync';
