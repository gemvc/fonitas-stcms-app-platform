<?php

declare(strict_types=1);

namespace Fonitas\Platform\Gallery;

use PDO;

/** MySQL persistence for owner-managed gallery items and validated image binaries. */
final class GalleryRepository
{
    private const META_COLUMNS = 'id, application_id, name, title, link_url, description, image_mime, image_etag, sort_order, is_published, created_at';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<GalleryItem> */
    public function listPublished(?string $applicationId = null, int $limit = 100): array
    {
        $bounded = max(1, min(200, $limit));
        if ($applicationId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT ' . self::META_COLUMNS . ' FROM gallery_items
                 WHERE is_published = 1 AND application_id = ?
                 ORDER BY sort_order ASC, id DESC LIMIT ?'
            );
            $stmt->bindValue(1, $applicationId);
            $stmt->bindValue(2, $bounded, PDO::PARAM_INT);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT ' . self::META_COLUMNS . ' FROM gallery_items
                 WHERE is_published = 1
                 ORDER BY sort_order ASC, id DESC LIMIT ?'
            );
            $stmt->bindValue(1, $bounded, PDO::PARAM_INT);
        }
        $stmt->execute();
        return array_map(self::hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<GalleryItem> */
    public function listAll(int $limit = 200): array
    {
        $bounded = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::META_COLUMNS . ' FROM gallery_items
             ORDER BY sort_order ASC, id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $bounded, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(self::hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function find(int $id): ?GalleryItem
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT ' . self::META_COLUMNS . ' FROM gallery_items WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * Lightweight metadata lookup (0 bytes of image_data BLOB) for conditional 304 checks.
     *
     * @return array{mime: string, etag: string, published: bool}|null
     */
    public function findImageMeta(int $id, bool $includeUnpublished): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $sql = 'SELECT image_mime, image_etag, is_published FROM gallery_items WHERE id = ?'
            . ($includeUnpublished ? '' : ' AND is_published = 1');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'mime' => (string) $row['image_mime'],
            'etag' => (string) $row['image_etag'],
            'published' => (int) $row['is_published'] === 1,
        ];
    }

    /** @return array{mime: string, etag: string, data: string, published: bool}|null */
    public function findImage(int $id, bool $includeUnpublished): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $sql = 'SELECT image_mime, image_etag, image_data, is_published FROM gallery_items WHERE id = ?'
            . ($includeUnpublished ? '' : ' AND is_published = 1');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'mime' => (string) $row['image_mime'],
            'etag' => (string) $row['image_etag'],
            'data' => \Fonitas\Platform\Installation\SqlDialect::blobToString($row['image_data']) ?? '',
            'published' => (int) $row['is_published'] === 1,
        ];
    }

    /**
     * @param array{application_id: ?string, name: string, title: string, link_url: ?string, description: string, sort_order: int, is_published: bool} $meta
     * @param array{mime: string, etag: string, data: string} $image
     */
    public function create(array $meta, array $image, int $ownerId): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO gallery_items
                (application_id, name, title, link_url, description, image_mime, image_etag, image_data, sort_order, is_published, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bindValue(1, $meta['application_id']);
        $stmt->bindValue(2, $meta['name']);
        $stmt->bindValue(3, $meta['title']);
        $stmt->bindValue(4, $meta['link_url']);
        $stmt->bindValue(5, $meta['description']);
        $stmt->bindValue(6, $image['mime']);
        $stmt->bindValue(7, $image['etag']);
        $stmt->bindValue(8, $image['data'], PDO::PARAM_LOB);
        $stmt->bindValue(9, $meta['sort_order'], PDO::PARAM_INT);
        $stmt->bindValue(10, $meta['is_published'] ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(11, $ownerId, PDO::PARAM_INT);
        $stmt->execute();
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array{application_id: ?string, name: string, title: string, link_url: ?string, description: string, sort_order: int, is_published: bool} $meta
     * @param array{mime: string, etag: string, data: string}|null $image
     */
    public function update(int $id, array $meta, ?array $image = null): bool
    {
        if ($id <= 0) {
            return false;
        }
        if ($image !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE gallery_items
                 SET application_id = ?, name = ?, title = ?, link_url = ?, description = ?,
                     image_mime = ?, image_etag = ?, image_data = ?, sort_order = ?, is_published = ?
                 WHERE id = ?'
            );
            $stmt->bindValue(1, $meta['application_id']);
            $stmt->bindValue(2, $meta['name']);
            $stmt->bindValue(3, $meta['title']);
            $stmt->bindValue(4, $meta['link_url']);
            $stmt->bindValue(5, $meta['description']);
            $stmt->bindValue(6, $image['mime']);
            $stmt->bindValue(7, $image['etag']);
            $stmt->bindValue(8, $image['data'], PDO::PARAM_LOB);
            $stmt->bindValue(9, $meta['sort_order'], PDO::PARAM_INT);
            $stmt->bindValue(10, $meta['is_published'] ? 1 : 0, PDO::PARAM_INT);
            $stmt->bindValue(11, $id, PDO::PARAM_INT);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE gallery_items
                 SET application_id = ?, name = ?, title = ?, link_url = ?, description = ?,
                     sort_order = ?, is_published = ?
                 WHERE id = ?'
            );
            $stmt->bindValue(1, $meta['application_id']);
            $stmt->bindValue(2, $meta['name']);
            $stmt->bindValue(3, $meta['title']);
            $stmt->bindValue(4, $meta['link_url']);
            $stmt->bindValue(5, $meta['description']);
            $stmt->bindValue(6, $meta['sort_order'], PDO::PARAM_INT);
            $stmt->bindValue(7, $meta['is_published'] ? 1 : 0, PDO::PARAM_INT);
            $stmt->bindValue(8, $id, PDO::PARAM_INT);
        }
        $stmt->execute();
        return $this->find($id) !== null;
    }

    public function delete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $stmt = $this->pdo->prepare('DELETE FROM gallery_items WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() === 1;
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): GalleryItem
    {
        return new GalleryItem(
            (int) $row['id'],
            is_string($row['application_id']) && $row['application_id'] !== '' ? $row['application_id'] : null,
            (string) $row['name'],
            (string) $row['title'],
            is_string($row['link_url']) && $row['link_url'] !== '' ? $row['link_url'] : null,
            (string) $row['description'],
            (string) $row['image_mime'],
            (string) $row['image_etag'],
            (int) $row['sort_order'],
            (int) $row['is_published'] === 1,
            (string) $row['created_at'],
        );
    }
}
