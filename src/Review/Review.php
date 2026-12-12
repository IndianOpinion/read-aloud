<?php

declare(strict_types=1);

namespace IndianOpinion\ReadAloud\Review;

use IndianOpinion\ReadAloud\Clock\Clock;
use IndianOpinion\ReadAloud\Data\Records;
use IndianOpinion\ReadAloud\Data\Status;
use IndianOpinion\ReadAloud\Exception\StorageException;
use IndianOpinion\ReadAloud\Jobs\Queue;
use IndianOpinion\ReadAloud\Settings\Settings;
use IndianOpinion\ReadAloud\Storage\AudioStore;
use IndianOpinion\ReadAloud\Storage\ChunkCache;
use IndianOpinion\ReadAloud\Storage\MovableStore;
use IndianOpinion\ReadAloud\Support\EventLog;

/**
 * Approve, reject and remove (PRD 4.8 and 4.13). Callers check the
 * capability and the nonce; this class changes state.
 *
 * There is no automatic approval, now or as a setting.
 */
final class Review
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Records $records,
        private readonly Queue $queue,
        private readonly AudioStore $store,
        private readonly ChunkCache $cache,
        private readonly Clock $clock,
        private readonly EventLog $log
    ) {
    }

    /** May this user review audio for this post? */
    public static function canReview(int $postId, ?int $userId = null): bool
    {
        $capability = (string) apply_filters('read_aloud_capability', 'edit_post', 'review');
        if ($userId !== null) {
            return user_can($userId, $capability, $postId);
        }

        return current_user_can($capability, $postId);
    }

    public static function canManage(?int $userId = null): bool
    {
        $capability = (string) apply_filters('read_aloud_capability', 'manage_options', 'settings');

        return $userId !== null ? user_can($userId, $capability) : current_user_can($capability);
    }

    /**
     * @return true|\WP_Error
     */
    public function approve(int $postId, int $userId): bool|\WP_Error
    {
        $record = $this->records->get($postId);
        $pending = $record['pending'];
        if (!is_array($pending)) {
            return new \WP_Error('read_aloud_nothing_pending', 'There is no audio waiting for review.', ['status' => 409]);
        }
        $now = $this->clock->now();
        $oldKey = (string) $record['file_key'];
        $newChunks = isset($pending['chunks']) && is_array($pending['chunks']) ? array_values(array_map('strval', $pending['chunks'])) : [];
        if ($oldKey !== '' && $oldKey !== $pending['file_key']) {
            $record['previous'][] = [
                'file_key' => $oldKey,
                'delete_after' => $now + 3600 * $this->settings->int('grace_hours'),
            ];
            $oldChunks = is_array($record['chunks']) ? array_values(array_map('strval', $record['chunks'])) : [];
            $this->cache->touch($postId, array_values(array_diff($oldChunks, $newChunks)), (string) pathinfo($oldKey, PATHINFO_EXTENSION), $now);
        }
        foreach (['file_key', 'file_url', 'mime', 'bytes', 'duration', 'chars', 'provider', 'voice', 'model', 'locale', 'fingerprint', 'content_hash', 'render_hash', 'normaliser_version', 'generated_at'] as $field) {
            if (array_key_exists($field, $pending)) {
                $record[$field] = $pending[$field];
            }
        }
        $record['chunks'] = $newChunks;
        $record['pending'] = null;
        $record['approved_by'] = $userId;
        $record['approved_at'] = $now;
        $record['outdated'] = false;
        $record['status'] = is_array($record['job']) ? $record['status'] : Status::APPROVED;
        if ($record['status'] === Status::PENDING_REVIEW) {
            $record['status'] = Status::APPROVED;
        }
        $this->records->save($postId, $record);
        $this->log->add('approved', $postId, ['user' => $userId]);
        do_action('read_aloud_approved', $postId, $userId);
        $this->playerChanged($postId);

        return true;
    }

    /**
     * @return true|\WP_Error
     */
    public function reject(int $postId, int $userId): bool|\WP_Error
    {
        $record = $this->records->get($postId);
        $pending = $record['pending'];
        if (!is_array($pending)) {
            return new \WP_Error('read_aloud_nothing_pending', 'There is no audio waiting for review.', ['status' => 409]);
        }
        $key = (string) ($pending['file_key'] ?? '');
        if ($key !== '' && $key !== $record['file_key']) {
            $this->store->delete($key);
        }
        $record['rejected_hash'] = (string) ($pending['content_hash'] ?? '');
        $record['pending'] = null;
        if (!is_array($record['job'])) {
            $record['status'] = Queue::restingStatus($record);
        }
        $this->records->save($postId, $record);
        $this->log->add('rejected', $postId, ['user' => $userId]);
        do_action('read_aloud_rejected', $postId, $userId);
        $this->playerChanged($postId);

        return true;
    }

    /** Delete every file and the record, and turn audio off for the post. */
    public function remove(int $postId, int $userId = 0): void
    {
        $record = $this->records->get($postId);
        $this->queue->dropJob($postId, $record);
        foreach ($this->keys($record) as $key) {
            $this->store->delete($key);
        }
        $this->cache->deletePost($postId);
        $this->records->delete($postId);
        $this->records->setMode($postId, Records::MODE_OFF);
        $this->log->add('removed', $postId, ['user' => $userId]);
        $this->playerChanged($postId);
    }

    /** Permanent deletion of the post: files, chunks and record go. */
    public function purge(int $postId): void
    {
        if (!$this->records->exists($postId)) {
            $this->cache->deletePost($postId);
            return;
        }
        $record = $this->records->get($postId);
        $this->queue->dropJob($postId, $record);
        foreach ($this->keys($record) as $key) {
            $this->store->delete($key);
        }
        $this->cache->deletePost($postId);
        $this->records->delete($postId);
        delete_post_meta($postId, Records::META_MODE);
        $this->log->add('purged', $postId);
    }

    /**
     * Withdraw the public audio URL of a post that stopped being public.
     *
     * The player and REST already hide audio for a post that is not
     * published or has a password, but the file sat at a URL every reader
     * of the public post was given. When the post leaves public view, files
     * kept for the grace period are deleted and the approved file moves to a
     * new random key in the same folder, so the old URL stops serving it.
     * The audio is kept: when the post is public again the player uses the
     * new URL, with no synthesis and no new review. A store that cannot move
     * files has the approved file deleted, and the next publish generates it
     * again for review. The pending file was never public and stays.
     *
     * Runs once per withdrawal (`withdrawn_at`); publishing again resets it.
     * The `read_aloud_withdraw_hidden_audio` filter (default true) turns it
     * off for a post. `read_aloud_audio_withdrawn` fires with the post id,
     * the withdrawn URLs and `moved` or `deleted`, so a CDN that caches audio
     * can purge them.
     *
     * @return bool True when a file was moved or deleted.
     */
    public function syncVisibility(int $postId): bool
    {
        $post = get_post($postId);
        if (!$post instanceof \WP_Post || !$this->records->exists($postId)) {
            return false;
        }
        $record = $this->records->get($postId);
        if ($post->post_status === 'publish' && $post->post_password === '') {
            if ((int) $record['withdrawn_at'] > 0) {
                $record['withdrawn_at'] = 0;
                $this->records->save($postId, $record);
            }
            return false;
        }
        if ((int) $record['withdrawn_at'] > 0 || !(bool) apply_filters('read_aloud_withdraw_hidden_audio', true, $postId)) {
            return false;
        }

        $changed = false;
        $withdrawn = [];
        foreach (is_array($record['previous']) ? $record['previous'] : [] as $previous) {
            if (is_array($previous) && !empty($previous['file_key']) && $this->store->delete((string) $previous['file_key'])) {
                $withdrawn[] = $this->store->url((string) $previous['file_key']);
                $changed = true;
            }
        }
        $record['previous'] = [];

        $oldKey = (string) $record['file_key'];
        $action = 'none';
        if ($oldKey !== '' && $this->store->exists($oldKey)) {
            $withdrawn[] = $record['file_url'] !== '' ? (string) $record['file_url'] : $this->store->url($oldKey);
            $moved = null;
            if ($this->store instanceof MovableStore) {
                try {
                    $moved = $this->store->move($oldKey, self::withdrawnKey($postId, $oldKey));
                } catch (StorageException) {
                    $moved = null;
                }
            }
            if ($moved !== null) {
                $record['file_key'] = $moved->key;
                $record['file_url'] = $moved->url;
                $action = 'moved';
            } else {
                // Fail closed: a file that cannot move is deleted.
                $this->store->delete($oldKey);
                foreach (['file_key', 'file_url', 'mime', 'bytes', 'duration', 'fingerprint', 'content_hash', 'render_hash', 'generated_at', 'approved_by', 'approved_at', 'chunks'] as $field) {
                    $record[$field] = Records::defaults()[$field];
                }
                if (!is_array($record['job'])) {
                    $record['status'] = Queue::restingStatus($record);
                }
                $action = 'deleted';
            }
            $changed = true;
        }

        $record['withdrawn_at'] = $this->clock->now();
        $this->records->save($postId, $record);
        if ($changed) {
            $this->log->add('withdrawn', $postId, ['file' => $action]);
            // Purge these from a CDN that caches audio URLs.
            do_action('read_aloud_audio_withdrawn', $postId, $withdrawn, $action);
            $this->playerChanged($postId);
        }

        return $changed;
    }

    /** A fresh key in the same folder and shape as the old one. */
    private static function withdrawnKey(int $postId, string $oldKey): string
    {
        $folder = dirname($oldKey);
        $extension = (string) pathinfo($oldKey, PATHINFO_EXTENSION);

        return ($folder === '.' ? '' : $folder . '/') . $postId . '-' . bin2hex(random_bytes(6)) . '.' . $extension;
    }

    /**
     * @param array<string, mixed> $record
     * @return list<string>
     */
    private function keys(array $record): array
    {
        $keys = [];
        if ($record['file_key'] !== '') {
            $keys[] = (string) $record['file_key'];
        }
        if (is_array($record['pending']) && !empty($record['pending']['file_key'])) {
            $keys[] = (string) $record['pending']['file_key'];
        }
        foreach (is_array($record['previous']) ? $record['previous'] : [] as $previous) {
            if (is_array($previous) && !empty($previous['file_key'])) {
                $keys[] = (string) $previous['file_key'];
            }
        }

        return array_values(array_unique($keys));
    }

    public function playerChanged(int $postId): void
    {
        clean_post_cache($postId);
        do_action('read_aloud_player_changed', $postId);
    }
}
