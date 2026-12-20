<?php

declare(strict_types=1);

namespace Fonitas\Platform\Help;

use PDO;
use PDOException;

/** MySQL persistence and search for Help/Docs and FAQ articles. */
final class HelpRepository
{
    private const COLUMNS = 'id, application_id, slug, category, title_en, body_en, title_de, body_de, sort_order, is_published, updated_at';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<HelpArticle> */
    public function listPublished(?string $query = null, ?string $category = null, ?string $applicationId = null, int $limit = 100): array
    {
        $bounded = max(1, min(200, $limit));
        $where = ['is_published = 1'];
        $params = [];

        if ($category !== null && $category !== '') {
            $where[] = 'category = ?';
            $params[] = $category;
        }
        if ($applicationId !== null && $applicationId !== '') {
            $where[] = 'application_id = ?';
            $params[] = $applicationId;
        }
        if ($query !== null && $query !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
            $where[] = '(title_en LIKE ? OR body_en LIKE ? OR title_de LIKE ? OR body_de LIKE ? OR category LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
        }

        $sql = 'SELECT ' . self::COLUMNS . ' FROM help_articles WHERE ' . implode(' AND ', $where)
            . ' ORDER BY category ASC, sort_order ASC, id DESC LIMIT ?';
        $stmt = $this->pdo->prepare($sql);
        $i = 1;
        foreach ($params as $p) {
            $stmt->bindValue($i++, $p);
        }
        $stmt->bindValue($i, $bounded, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(self::hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<string> */
    public function publishedCategories(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT category FROM help_articles WHERE is_published = 1 ORDER BY category ASC');
        return $stmt !== false ? array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    public function findPublishedBySlug(string $slug): ?HelpArticle
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM help_articles WHERE slug = ? AND is_published = 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::hydrate($row) : null;
    }

    /** @return list<HelpArticle> */
    public function listAll(int $limit = 200): array
    {
        $bounded = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM help_articles ORDER BY sort_order ASC, id DESC LIMIT ?');
        $stmt->bindValue(1, $bounded, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(self::hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function find(int $id): ?HelpArticle
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM help_articles WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * @param array{application_id: ?string, slug: string, category: string, title_en: string, body_en: string, title_de: string, body_de: string, sort_order: int, is_published: bool} $data
     */
    public function create(array $data, int $ownerId): ?int
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO help_articles
                    (application_id, slug, category, title_en, body_en, title_de, body_de, sort_order, is_published, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $data['application_id'],
                $data['slug'],
                $data['category'],
                $data['title_en'],
                $data['body_en'],
                $data['title_de'],
                $data['body_de'],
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

    /**
     * @param array{application_id: ?string, slug: string, category: string, title_en: string, body_en: string, title_de: string, body_de: string, sort_order: int, is_published: bool} $data
     */
    public function update(int $id, array $data): bool
    {
        if ($id <= 0) {
            return false;
        }
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE help_articles
                 SET application_id = ?, slug = ?, category = ?, title_en = ?, body_en = ?,
                     title_de = ?, body_de = ?, sort_order = ?, is_published = ?
                 WHERE id = ?'
            );
            $stmt->execute([
                $data['application_id'],
                $data['slug'],
                $data['category'],
                $data['title_en'],
                $data['body_en'],
                $data['title_de'],
                $data['body_de'],
                $data['sort_order'],
                $data['is_published'] ? 1 : 0,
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
        $stmt = $this->pdo->prepare('DELETE FROM help_articles WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() === 1;
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): HelpArticle
    {
        return new HelpArticle(
            (int) $row['id'],
            is_string($row['application_id']) && $row['application_id'] !== '' ? $row['application_id'] : null,
            (string) $row['slug'],
            (string) $row['category'],
            (string) $row['title_en'],
            (string) $row['body_en'],
            (string) $row['title_de'],
            (string) $row['body_de'],
            (int) $row['sort_order'],
            (int) $row['is_published'] === 1,
            (string) $row['updated_at'],
        );
    }
}
