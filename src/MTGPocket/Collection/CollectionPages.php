<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Collection;

/*
 * Backward-compatibility alias for the relocated Discord UI pagination helper.
 * New callers should import {@see \MTGPocket\Panels\CollectionPages} directly.
 */
if (! class_exists(CollectionPages::class, false)) {
    class_alias(\MTGPocket\Panels\CollectionPages::class, CollectionPages::class);
}
