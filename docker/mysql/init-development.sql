-- Disposable development database only. Do not use these credentials in production.
CREATE USER 'fonitas_runtime'@'%' IDENTIFIED BY 'dev-runtime-only';
CREATE USER 'fonitas_migrator'@'%' IDENTIFIED BY 'dev-migrator-only';
GRANT SELECT ON fonitas.* TO 'fonitas_runtime'@'%';
GRANT ALL PRIVILEGES ON fonitas.* TO 'fonitas_migrator'@'%';
