<?php

declare(strict_types=1);

namespace Fonitas\Platform\Apps;

use PDO;

final class AppShowcaseRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<AppShowcase> */
    public function listPublished(): array
    {
        $rows = $this->pdo->query(
            'SELECT * FROM app_showcases WHERE is_published = 1 ORDER BY sort_order ASC, id DESC LIMIT 100'
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r) => AppShowcase::fromRow($r), $rows);
    }

    /** @return list<AppShowcase> */
    public function listAll(): array
    {
        $rows = $this->pdo->query(
            'SELECT * FROM app_showcases ORDER BY sort_order ASC, id DESC LIMIT 200'
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r) => AppShowcase::fromRow($r), $rows);
    }

    public function findPublishedBySlug(string $slug): ?AppShowcase
    {
        $stmt = $this->pdo->prepare('SELECT * FROM app_showcases WHERE slug = ? AND is_published = 1 LIMIT 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? AppShowcase::fromRow($row) : null;
    }

    public function findById(int $id): ?AppShowcase
    {
        $stmt = $this->pdo->prepare('SELECT * FROM app_showcases WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? AppShowcase::fromRow($row) : null;
    }

    public function findRelease(int $releaseId): ?AppRelease
    {
        $stmt = $this->pdo->prepare('SELECT * FROM app_releases WHERE id = ? LIMIT 1');
        $stmt->execute([$releaseId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? AppRelease::fromRow($row) : null;
    }

    public function slugExists(string $slug, int $excludeId = 0): bool
    {
        $stmt = $this->pdo->prepare('SELECT id FROM app_showcases WHERE slug = ? AND id <> ? LIMIT 1');
        $stmt->execute([$slug, $excludeId]);
        return $stmt->fetchColumn() !== false;
    }

    public function create(AppShowcase $app, int $ownerId): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO app_showcases (slug, application_id, name, tagline_en, tagline_de, description_en, description_de, platforms, requirements_en, requirements_de, install_guide_en, install_guide_de, sort_order, is_published, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $app->slug,
            $app->applicationId,
            $app->name,
            $app->taglineEn,
            $app->taglineDe,
            $app->descriptionEn,
            $app->descriptionDe,
            $app->platformsCsv(),
            $app->requirementsEn,
            $app->requirementsDe,
            $app->installGuideEn,
            $app->installGuideDe,
            $app->sortOrder,
            $app->isPublished ? 1 : 0,
            $ownerId,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(AppShowcase $app): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE app_showcases SET slug = ?, application_id = ?, name = ?, tagline_en = ?, tagline_de = ?, description_en = ?, description_de = ?, platforms = ?, requirements_en = ?, requirements_de = ?, install_guide_en = ?, install_guide_de = ?, sort_order = ?, is_published = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $app->slug,
            $app->applicationId,
            $app->name,
            $app->taglineEn,
            $app->taglineDe,
            $app->descriptionEn,
            $app->descriptionDe,
            $app->platformsCsv(),
            $app->requirementsEn,
            $app->requirementsDe,
            $app->installGuideEn,
            $app->installGuideDe,
            $app->sortOrder,
            $app->isPublished ? 1 : 0,
            $app->id,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function delete(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM app_showcases WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /** @return list<AppRelease> */
    public function releasesForShowcase(int $showcaseId, bool $publishedOnly = true): array
    {
        $sql = $publishedOnly
            ? 'SELECT * FROM app_releases WHERE showcase_id = ? AND is_published = 1 ORDER BY release_date DESC, id DESC LIMIT 100'
            : 'SELECT * FROM app_releases WHERE showcase_id = ? ORDER BY release_date DESC, id DESC LIMIT 100';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$showcaseId]);
        return array_map(static fn (array $r) => AppRelease::fromRow($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<int, string> Map of showcase_id => latest published version */
    public function latestVersionsByShowcase(): array
    {
        $rows = $this->pdo->query(
            'SELECT r.showcase_id, r.version FROM app_releases r
             INNER JOIN (SELECT showcase_id, MAX(id) AS max_id FROM app_releases WHERE is_published = 1 GROUP BY showcase_id) latest
             ON latest.max_id = r.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['showcase_id']] = (string) $row['version'];
        }
        return $map;
    }

    public function addRelease(AppRelease $release): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO app_releases (showcase_id, version, release_date, platform, download_url, sha256, file_name, file_size, file_mime, storage_key, notes_en, notes_de, is_published)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $release->showcaseId,
            $release->version,
            $release->releaseDate,
            $release->platform,
            $release->downloadUrl,
            $release->sha256,
            $release->fileName,
            $release->fileSize,
            $release->fileMime,
            $release->storageKey,
            $release->notesEn,
            $release->notesDe,
            $release->isPublished ? 1 : 0,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function deleteRelease(int $releaseId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM app_releases WHERE id = ?');
        $stmt->execute([$releaseId]);
        return $stmt->rowCount() > 0;
    }
}
