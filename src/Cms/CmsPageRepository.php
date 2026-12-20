<?php

declare(strict_types=1);

namespace Fonitas\Platform\Cms;

use PDO;
use PDOException;

/** MySQL persistence for owner-managed custom static pages. */
final class CmsPageRepository
{
    private const COLUMNS = 'id, slug, title_en, body_en, title_de, body_de, show_in_footer, sort_order, is_published, updated_at';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findPublishedBySlug(string $slug): ?CmsPage
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM cms_pages WHERE slug = ? AND is_published = 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::hydrate($row) : null;
    }

    /** @return list<array{slug: string, title: string}> */
    public function footerLinks(string $lang): array
    {
        $stmt = $this->pdo->query(
            'SELECT slug, title_en, title_de FROM cms_pages
             WHERE is_published = 1 AND show_in_footer = 1
             ORDER BY sort_order ASC, id ASC LIMIT 20'
        );
        $de = $lang === 'de';
        $links = [];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $links[] = [
                'slug' => (string) $row['slug'],
                'title' => (string) ($de ? $row['title_de'] : $row['title_en']),
            ];
        }
        return $links;
    }

    /** @return list<CmsPage> */
    public function listAll(int $limit = 100): array
    {
        $bounded = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM cms_pages ORDER BY sort_order ASC, id DESC LIMIT ?');
        $stmt->bindValue(1, $bounded, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(self::hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function find(int $id): ?CmsPage
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM cms_pages WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::hydrate($row) : null;
    }

    /** @param array{slug: string, title_en: string, body_en: string, title_de: string, body_de: string, show_in_footer: bool, sort_order: int, is_published: bool} $data */
    public function create(array $data, int $ownerId): ?int
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO cms_pages (slug, title_en, body_en, title_de, body_de, show_in_footer, sort_order, is_published, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $data['slug'],
                $data['title_en'],
                $data['body_en'],
                $data['title_de'],
                $data['body_de'],
                $data['show_in_footer'] ? 1 : 0,
                $data['sort_order'],
                $data['is_published'] ? 1 : 0,
                $ownerId,
            ]);
            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                return null;
            }
            throw $e;
        }
    }

    /** @param array{slug: string, title_en: string, body_en: string, title_de: string, body_de: string, show_in_footer: bool, sort_order: int, is_published: bool} $data */
    public function update(int $id, array $data, int $ownerId): bool
    {
        if ($id <= 0) {
            return false;
        }
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE cms_pages
                 SET slug = ?, title_en = ?, body_en = ?, title_de = ?, body_de = ?,
                     show_in_footer = ?, sort_order = ?, is_published = ?, updated_by = ?
                 WHERE id = ?'
            );
            $stmt->execute([
                $data['slug'],
                $data['title_en'],
                $data['body_en'],
                $data['title_de'],
                $data['body_de'],
                $data['show_in_footer'] ? 1 : 0,
                $data['sort_order'],
                $data['is_published'] ? 1 : 0,
                $ownerId,
                $id,
            ]);
            return $this->find($id) !== null;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                return false;
            }
            throw $e;
        }
    }

    public function delete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $stmt = $this->pdo->prepare('DELETE FROM cms_pages WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() === 1;
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): CmsPage
    {
        return new CmsPage(
            (int) $row['id'],
            (string) $row['slug'],
            (string) $row['title_en'],
            (string) $row['body_en'],
            (string) $row['title_de'],
            (string) $row['body_de'],
            (int) $row['show_in_footer'] === 1,
            (int) $row['sort_order'],
            (int) $row['is_published'] === 1,
            (string) $row['updated_at'],
        );
    }
}
