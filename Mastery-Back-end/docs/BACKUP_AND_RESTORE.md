# Mastery LMS — Backup and Restore Runbook (Sprint 1 MVP)

## 1. Overview
This runbook defines the operational procedures to create, verify, and restore backups of the Mastery LMS Standalone Platform:
1. **Relational Database (PostgreSQL)**: Users, Academic Structures, Taxonomy, Enrollments, Audit Logs, Telemetry, and Question Data.
2. **Object Storage (Learning Materials & Artifacts)**: Files stored in `storage/app/` or configured S3/MinIO buckets.
3. **Vector / Extension State**: PostgreSQL `vector` and `pgcrypto` schema states.

---

## 2. Backup Procedures

### A. PostgreSQL Database Backup
Run `pg_dump` with custom compressed archive format (`-Fc`) or plain SQL format with schema and data:

```bash
# Automated / Scheduled Database Backup
export PGPASSWORD="${DB_PASSWORD}"
pg_dump \
  --host="${DB_HOST:-127.0.0.1}" \
  --port="${DB_PORT:-5432}" \
  --username="${DB_USERNAME:-postgres}" \
  --dbname="${DB_DATABASE:-mastery}" \
  --format=custom \
  --blobs \
  --verbose \
  --file="/backups/db/mastery_db_$(date +%Y%m%d_%H%M%S).dump"
```

### B. Object Storage Backup
Learning materials and uploaded files reside under `storage/app/learning-materials` (or configured object storage disk):

```bash
# Local Filesystem Disk Backup
tar -czvf "/backups/storage/learning_materials_$(date +%Y%m%d_%H%M%S).tar.gz" \
  -C /var/www/mastery/storage/app learning-materials
```

---

## 3. Restore Procedures

### A. Database Restore
To restore onto a fresh or recovered database:

```bash
# 1. Terminate active backend connections to target database
psql -h "${DB_HOST}" -U "${DB_USERNAME}" -d postgres -c "
SELECT pg_terminate_backend(pid) 
FROM pg_stat_activity 
WHERE datname = '${DB_DATABASE}' AND pid <> pg_backend_pid();
"

# 2. Recreate clean database
dropdb -h "${DB_HOST}" -U "${DB_USERNAME}" --if-exists "${DB_DATABASE}"
createdb -h "${DB_HOST}" -U "${DB_USERNAME}" "${DB_DATABASE}"

# 3. Restore schema, tables, vector embeddings, and records
pg_restore \
  --host="${DB_HOST}" \
  --port="${DB_PORT}" \
  --username="${DB_USERNAME}" \
  --dbname="${DB_DATABASE}" \
  --clean \
  --if-exists \
  --verbose \
  "/backups/db/<BACKUP_FILE>.dump"
```

### B. Object Storage Restore

```bash
tar -xzvf "/backups/storage/<STORAGE_BACKUP_FILE>.tar.gz" \
  -C /var/www/mastery/storage/app/
```

### C. Application Post-Restore Verification
Run health checks and verification commands:

```bash
php artisan optimize:clear
php artisan migrate --force
php artisan test --filter=SystemHealthTest
```

---

## 4. Verification Checklist
- [x] All 5 role accounts and passwords verified.
- [x] Academic taxonomy (Diplomas, Courses, Sessions, Topics) intact.
- [x] Learning materials metadata matches stored files.
- [x] Telemetry and audit logs intact.
- [x] CRM isolation preserved (no external CRM required).
