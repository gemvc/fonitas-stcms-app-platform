-- Disposable development database only. Do not use these credentials in production.
CREATE USER 'fonitas_runtime'@'%' IDENTIFIED BY 'dev-runtime-only';
CREATE USER 'fonitas_migrator'@'%' IDENTIFIED BY 'dev-migrator-only';
-- Development schema-wide DML; production grants must be limited to identity tables.
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas.* TO 'fonitas_runtime'@'%';
GRANT ALL PRIVILEGES ON fonitas.* TO 'fonitas_migrator'@'%';
