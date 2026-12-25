<?php

declare(strict_types=1);

namespace Fonitas\Platform\Marketing;

use PDO;

final class MarketingRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<EmailTemplate> */
    public function listTemplates(): array
    {
        $rows = $this->pdo->query('SELECT * FROM marketing_email_templates ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r) => EmailTemplate::fromRow($r), $rows);
    }

    public function findTemplate(int $id): ?EmailTemplate
    {
        $stmt = $this->pdo->prepare('SELECT * FROM marketing_email_templates WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? EmailTemplate::fromRow($row) : null;
    }

    public function slugExists(string $slug, int $excludeId = 0): bool
    {
        $stmt = $this->pdo->prepare('SELECT id FROM marketing_email_templates WHERE slug = ? AND id <> ? LIMIT 1');
        $stmt->execute([$slug, $excludeId]);
        return $stmt->fetchColumn() !== false;
    }

    public function createTemplate(EmailTemplate $t, int $ownerId): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO marketing_email_templates (slug, name, category, subject_en, subject_de, headline_en, headline_de, body_en, body_de, cta_label_en, cta_label_de, cta_url, accent_color, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $t->slug, $t->name, $t->category,
            $t->subjectEn, $t->subjectDe,
            $t->headlineEn, $t->headlineDe,
            $t->bodyEn, $t->bodyDe,
            $t->ctaLabelEn, $t->ctaLabelDe,
            $t->ctaUrl, $t->accentColor, $ownerId,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function updateTemplate(EmailTemplate $t, int $ownerId): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE marketing_email_templates SET slug = ?, name = ?, category = ?, subject_en = ?, subject_de = ?, headline_en = ?, headline_de = ?, body_en = ?, body_de = ?, cta_label_en = ?, cta_label_de = ?, cta_url = ?, accent_color = ?, updated_by = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $t->slug, $t->name, $t->category,
            $t->subjectEn, $t->subjectDe,
            $t->headlineEn, $t->headlineDe,
            $t->bodyEn, $t->bodyDe,
            $t->ctaLabelEn, $t->ctaLabelDe,
            $t->ctaUrl, $t->accentColor, $ownerId, $t->id,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function deleteTemplate(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM marketing_email_templates WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    public function seedStarterPresets(string $origin, int $ownerId): int
    {
        $added = 0;
        foreach (EmailTemplate::starterPresets($origin) as $preset) {
            if (!$this->slugExists($preset->slug)) {
                $this->createTemplate($preset, $ownerId);
                ++$added;
            }
        }
        return $added;
    }

    /** Count verified local customers eligible for marketing emails (excluding unsubscribed). */
    public function eligibleRecipientCount(): int
    {
        return (int) $this->pdo->query(
            'SELECT COUNT(*) FROM identity_users u
             LEFT JOIN marketing_unsubscribes unsub ON unsub.email = u.email
             WHERE u.verified_at IS NOT NULL AND unsub.id IS NULL'
        )->fetchColumn();
    }

    public function unsubscribedCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM marketing_unsubscribes')->fetchColumn();
    }

    /**
     * Snapshot a template into a campaign and enqueue per-recipient mail jobs for all verified subscribed users.
     *
     * @return array{campaign_id: int, recipients: int}
     */
    public function launchCampaignFromTemplate(EmailTemplate $template, string $language, string $title, int $ownerId): array
    {
        $lang = $language === 'de' ? 'de' : 'en';
        $view = $template->forView($lang);

        $emails = $this->pdo->query(
            'SELECT u.email FROM identity_users u
             LEFT JOIN marketing_unsubscribes unsub ON unsub.email = u.email
             WHERE u.verified_at IS NOT NULL AND unsub.id IS NULL
             ORDER BY u.id ASC LIMIT 5000'
        )->fetchAll(PDO::FETCH_COLUMN);

        $count = count($emails);
        $status = $count === 0 ? 'completed' : 'queued';

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO marketing_campaigns (template_id, title, language, subject, headline, body, cta_label, cta_url, accent_color, status, total_recipients, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $template->id > 0 ? $template->id : null,
                $title,
                $lang,
                $view['subject'],
                $view['headline'],
                $view['body'],
                $view['cta_label'],
                $view['cta_url'],
                $view['accent_color'],
                $status,
                $count,
                $ownerId,
            ]);
            $campaignId = (int) $this->pdo->lastInsertId();

            if ($count > 0) {
                $jobStmt = $this->pdo->prepare(
                    'INSERT INTO marketing_mail_jobs (campaign_id, recipient_email, unsubscribe_token) VALUES (?, ?, ?)'
                );
                foreach ($emails as $email) {
                    if (is_string($email) && $email !== '') {
                        $jobStmt->execute([$campaignId, $email, bin2hex(random_bytes(32))]);
                    }
                }
            }
            $this->pdo->commit();
            return ['campaign_id' => $campaignId, 'recipients' => $count];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return list<array<string, mixed>> */
    public function listCampaigns(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM marketing_campaigns ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findCampaign(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM marketing_campaigns WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function unsubscribeByToken(string $token): bool
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT recipient_email FROM marketing_mail_jobs WHERE unsubscribe_token = ? LIMIT 1');
        $stmt->execute([$token]);
        $email = $stmt->fetchColumn();
        if (!is_string($email) || $email === '') {
            return false;
        }
        $ins = $this->pdo->prepare(\Fonitas\Platform\Installation\SqlDialect::insertIgnoreSql(
            $this->pdo,
            'marketing_unsubscribes',
            ['email'],
            ['email'],
        ));
        $ins->execute([$email]);
        return true;
    }
}
