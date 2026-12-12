<?php

declare(strict_types=1);

namespace IndianOpinion\ReadAloud\Storage;

use IndianOpinion\ReadAloud\Exception\StorageException;

/**
 * An audio store that can give a stored file a new key without copying it
 * through PHP. The plugin uses it to retire a public URL while keeping the
 * audio: when a post stops being public, its approved file moves to a new,
 * undisclosed key. A store without it has the file deleted instead.
 */
interface MovableStore extends AudioStore
{
    /**
     * Move the file under $fromKey to $toKey. $toKey must not exist yet.
     *
     * @throws StorageException
     */
    public function move(string $fromKey, string $toKey): StoredFile;
}
