-- Optional first Platform Owner bootstrap template.
-- Replace every REPLACE_WITH_* placeholder locally before running; do not commit real credentials or hashes.
START TRANSACTION;
SET @gatherly_owner_id = 'REPLACE_WITH_PLATFORM_USER_ID';
SET @gatherly_owner_audit_id = 'REPLACE_WITH_AUDIT_ID';
SET @gatherly_owner_hash = 'REPLACE_WITH_BCRYPT_PASSWORD_HASH';
SET @gatherly_owner_email = 'REPLACE_WITH_OWNER_EMAIL';
INSERT INTO platform_users (platform_user_id,email,password,first_name,last_name,role,status,created_at,updated_at)
SELECT @gatherly_owner_id,@gatherly_owner_email,@gatherly_owner_hash,'REPLACE_WITH_FIRST_NAME','REPLACE_WITH_LAST_NAME','platform_owner','active',NOW(),NOW() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM platform_users WHERE role='platform_owner') AND NOT EXISTS (SELECT 1 FROM platform_users WHERE email=@gatherly_owner_email);
SET @gatherly_owner_inserted = ROW_COUNT();
INSERT INTO platform_audit_logs (audit_id,actor_id,actor_role,action,resource_type,resource_id,target_tenant_id,ip_address,user_agent,outcome,details,created_at)
SELECT @gatherly_owner_audit_id,'system','system','platform.owner.bootstrap','platform_user',@gatherly_owner_id,NULL,NULL,NULL,'success',JSON_OBJECT('method','local_db_seed','email',@gatherly_owner_email),NOW() FROM DUAL WHERE @gatherly_owner_inserted=1;
COMMIT;
SELECT platform_user_id,email,role,status FROM platform_users WHERE platform_user_id=@gatherly_owner_id;
