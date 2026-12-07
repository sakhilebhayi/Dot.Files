<?php

namespace App\Services\Connect;

use App\Models\File;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Hub\Registry;
use Dot\Connect\Support\Connect;

/**
 * "Open in ..." for a document (R-81 phase 3): the other Dot platforms that say, in InfoDot's registry, that they can
 * open a file of this kind from Dot.Files. Only platforms the person may use in the file's company are offered, so
 * nobody is sent to a door that will not open. The link carries the document's uuid and nothing else; the platform
 * fetches the file in the person's own name, which is where permission is checked.
 *
 * Offers nothing when Dot Connect is off, the company or person is not known to InfoDot, or InfoDot cannot say.
 */
class OpenIn
{
    public function __construct(private Registry $registry, private PersonContext $people) {}

    /** @return list<array{platform: string, name: string, label: string, url: string}> */
    public function offers(File $file, User $user): array
    {
        $company = (string) Team::whereKey($file->team_id)->value('infodot_team_uuid');
        $person = (string) $user->infodot_user_uuid;

        if (! Connect::enabled() || $company === '' || $person === '' || $file->isTrashed()) {
            return [];
        }

        $offers = $this->registry->opens('files', pathinfo((string) $file->name, PATHINFO_EXTENSION), (string) $file->uuid);

        if ($offers === []) {
            return [];
        }

        $usable = (array) ($this->people->company($person, $company)['platforms'] ?? []);

        return array_values(array_filter($offers, fn (array $offer) => in_array($offer['platform'], $usable, true)));
    }
}
