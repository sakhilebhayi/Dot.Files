<?php

namespace App\Services;

use App\Models\Folder;
use App\Models\Obj;
use App\Models\Team;
use App\Support\TakeTurns;

/**
 * Lays down a folder template (App\Support\FolderTemplates) inside one live folder of one company, in one transaction.
 * A live folder of the same name (ignoring case) already under the same parent is used as it is, so making a template
 * twice, or over a tree the company started by hand, adds only what is missing. Nothing is moved, renamed or deleted,
 * and a folder in the trash is never brought back.
 */
final class FolderTree
{
    /**
     * @param  list<array{name: string, children: list<string>}>  $folders
     * @return array{created: int, reused: int}
     */
    public function make(Team $team, Obj $parent, array $folders): array
    {
        return TakeTurns::on($team, function () use ($team, $parent, $folders): array {
            $counts = ['created' => 0, 'reused' => 0];

            foreach ($folders as $folder) {
                $top = $this->folderIn($team, $parent, $folder['name'], $counts);

                foreach ($folder['children'] as $child) {
                    $this->folderIn($team, $top, $child, $counts);
                }
            }

            return $counts;
        });
    }

    /**
     * How many of the template's folders are not yet inside the parent, by the same rule make() uses. Nothing is written.
     *
     * @param  list<array{name: string, children: list<string>}>  $folders
     */
    public function missing(Team $team, Obj $parent, array $folders): int
    {
        $missing = 0;

        foreach ($folders as $folder) {
            $top = $this->existingIn($team, $parent, $folder['name']);

            if ($top === null) {
                $missing += 1 + count(array_unique(array_map('mb_strtolower', $folder['children'])));

                continue;
            }

            $seen = [];
            foreach ($folder['children'] as $child) {
                $key = mb_strtolower($child);
                if (! isset($seen[$key]) && $this->existingIn($team, $top, $child) === null) {
                    $missing++;
                }
                $seen[$key] = true;
            }
        }

        return $missing;
    }

    private function existingIn(Team $team, Obj $parent, string $name): ?Obj
    {
        return Obj::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('parent_id', $parent->id)
            ->where('objectable_type', 'folder')
            ->whereNull('trashed_at')
            ->whereIn('objectable_id', Folder::withoutGlobalScopes()->where('team_id', $team->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->select('id'))
            ->orderBy('id')
            ->get()
            // MariaDB finds "Resumé" for "Resume"; those are two folders.
            ->first(fn (Obj $o) => mb_strtolower((string) $o->objectable()->withoutGlobalScopes()->first()?->name) === mb_strtolower($name));
    }

    /** @param  array{created: int, reused: int}  $counts */
    private function folderIn(Team $team, Obj $parent, string $name, array &$counts): Obj
    {
        $existing = $this->existingIn($team, $parent, $name);

        if ($existing !== null) {
            $counts['reused']++;

            return $existing;
        }

        // The same two writes as FileBrowser::createFolder: the folder row, then its place in the tree.
        $object = $team->objects()->make(['parent_id' => $parent->id]);
        $object->objectable()->associate($team->folders()->create(['name' => $name]));
        $object->save();
        $counts['created']++;

        return $object;
    }
}
