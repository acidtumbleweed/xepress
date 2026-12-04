<?php

namespace Xepress\Controller;

use Xepress\Content\Images;
use Xepress\Content\MediaStore;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\MediaFolderRepository;
use Xepress\Repository\MediaRepository;
use Xepress\Security\Auth;
use Xepress\Security\Roles;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\View\Present;
use Xepress\View\View;

/**
 * Admin → Media: the library of uploaded files, in folders and sub-folders, as a file manager (public/assets/media.js).
 * Folders only organise the library (a file's address never changes), so files and folders can be moved freely.
 *
 * Deleting puts files and folders in the recycle bin (?bin=1): a folder goes with everything inside it, files stay on
 * disk (and keep working where they're used) until the bin is emptied or they're deleted from it for good.
 *
 * Every action answers JSON with ?format=json (the file manager and the editors' pickers) and redirects otherwise.
 *
 * Who may do what (Roles): everyone with the admin can browse and pick files; authors and up upload, make folders and
 * change or delete the files they uploaded; editors and up change anything, rename/move/delete folders and use the bin.
 */
final class MediaController
{
    public function __construct(
        private readonly MediaRepository $media,
        private readonly MediaFolderRepository $folders,
        private readonly MediaStore $store,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        /** Images::Options applied to every new image (setting media.optimise), null = upload as they are. */
        private readonly ?array $optimiseUploads = null,
    ) {}

    /** The file manager (HTML), or one folder's listing (JSON). */
    public function Index(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $request->WantsJson() ? Response::Json(['files' => [], 'folders' => [], 'error' => 'Please sign in again.'], 403) : $guard;

        $folderId = $this->FolderParam($request->Query('folder'));
        if ($request->Query('bin') === '1' && $this->auth->Can('media.all'))
            $listing = $this->BinListing($request, $folderId !== null && $this->folders->FindBinned($folderId) !== null ? $folderId : null);
        else
        {
            if ($folderId !== null && $this->folders->Find($folderId) === null)
                $folderId = null;
            $listing = $this->Listing($request, $folderId, trim($request->Query('q')), $request->Query('type') === 'images');
        }

        if ($request->WantsJson())
            return Response::Json($listing);

        $base = $request->Url('/admin/media');
        $totals = $this->media->Totals();
        $config = [
            'folder' => $folderId,
            'listing' => $listing,
            'urls' => [
                'base' => $base, 'upload' => $base . '?format=json', 'folders' => "$base/folders", 'move' => "$base/move",
                'delete' => "$base/delete", 'file' => "$base/", 'restore' => "$base/restore", 'purge' => "$base/purge", 'optimise' => "$base/optimise",
            ],
            'token' => $this->csrf->Token(),
            'can' => ['upload' => $this->auth->Can('media.upload'), 'all' => $this->auth->Can('media.all'), 'me' => $this->Me()],
            'maxBytes' => $this->store->MaxBytes(),
            'optimise' => ['formats' => array_values(array_filter(array_keys(Images::FORMATS), [Images::class, 'CanWrite']))],
            'maxSize' => MediaStore::Bytes($this->store->MaxBytes()),
        ];
        return $this->view->Render('admin/media', [
            'config' => json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
            'totals' => ['count' => $totals['count'], 'size' => MediaStore::Bytes($totals['bytes'])],
            'maxSize' => $config['maxSize'],
            'storage' => $this->store->Quota()?->Meter(),
            'storageUrl' => $this->auth->Can('storage') ? $request->Url('/admin/tools/storage') : '',
        ]);
    }

    /**
     * What a folder holds: its folders and files, where it is (path), and the whole tree (for the side panel). With a
     * search, files from every folder that match.
     */
    private function Listing(Request $request, ?int $folderId, string $search, bool $imagesOnly): array
    {
        $counts = $this->folders->FileCounts();
        $folderView = fn(array $f) => [
            'id' => $f['id'], 'name' => $f['name'], 'parent' => $f['parent_id'], 'count' => $counts[$f['id']] ?? 0,
            'folders' => count($this->folders->Children($f['id'])),
        ];
        return [
            'folder' => $folderId,
            'search' => $search,
            'folders' => $search === '' ? array_map($folderView, $this->folders->Children($folderId)) : [],
            'files' => array_map(fn(array $row) => Present::Media($row, $request), $this->media->InFolder($folderId, $imagesOnly, $search)),
            'path' => array_map(fn(array $f) => ['id' => $f['id'], 'name' => $f['name']], $this->folders->Path($folderId)),
            'tree' => array_map($folderView, array_values($this->folders->All())),
            'topCount' => $counts[0] ?? 0,
            'bin' => false,
            'binCount' => $this->BinCount(),
        ];
    }

    /**
     * What's in the recycle bin: at its top (null), what was deleted from the library; in a binned folder, what was
     * in it. Files carry when they were deleted.
     */
    private function BinListing(Request $request, ?int $folderId): array
    {
        $counts = $this->folders->FileCounts();
        $binned = $this->folders->AllBinned();
        $folderView = fn(array $f) => [
            'id' => $f['id'], 'name' => $f['name'], 'parent' => $f['parent_id'], 'count' => $counts[$f['id']] ?? 0,
            'folders' => count($this->folders->Children($f['id'])),
        ];
        $binFolder = fn(array $f) => [
            'id' => $f['id'], 'name' => $f['name'], 'parent' => $f['parent_id'], 'deleted' => $f['deleted_at'],
            'count' => count($this->media->BinnedIn($f['id'], $binned)), 'folders' => count($this->folders->BinnedIn($f['id'])),
        ];
        $totals = $this->media->BinTotals();
        return [
            'folder' => $folderId,
            'search' => '',
            'bin' => true,
            'folders' => array_map($binFolder, $this->folders->BinnedIn($folderId)),
            'files' => array_map(fn(array $row) => Present::Media($row, $request) + ['deleted' => $row['deleted_at']], $this->media->BinnedIn($folderId, $binned)),
            'path' => array_map(fn(array $f) => ['id' => $f['id'], 'name' => $f['name']], $this->folders->BinPath($folderId)),
            'tree' => array_map($folderView, array_values($this->folders->All())),
            'topCount' => $counts[0] ?? 0,
            'binCount' => $this->BinCount(),
            'binFiles' => $totals['count'],
            'binSize' => MediaStore::Bytes($totals['bytes']),
        ];
    }

    /** Things at the top of the bin (a deleted folder counts once, whatever's inside it). */
    private function BinCount(): int
    {
        return count($this->folders->BinnedIn(null)) + count($this->media->BinnedIn(null, $this->folders->AllBinned()));
    }

    /**
     * Uploads one or more files into the folder in "folder" (form or query). The editors and the file manager post
     * with ?format=json and get the stored files back (with any errors).
     */
    public function Upload(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => 'Please sign in again.', 'files' => []], 403) : $guard;
        if (!$this->auth->Can('media.upload'))
            return $this->Answer($request, false, self::NOT_ALLOWED, null, ['files' => []]);

        $folderId = $this->FolderParam($request->Input('folder', $request->Query('folder')));
        if ($folderId !== null && $this->folders->Find($folderId) === null)
            $folderId = null;

        $stored = [];
        $errors = [];
        foreach ($request->files as $file)
        {
            try
            {
                $saved = $this->store->Store($file, ['optimise' => $this->optimiseUploads]);
                $id = $this->media->Add($saved['path'], $saved['name'], $saved['mime'], $saved['size'], $saved['width'], $saved['height'], $folderId, $this->Me(), $saved['variants']);
                $stored[] = Present::Media($this->media->Find($id), $request);
            }
            catch (\RuntimeException $e)
            {
                $errors[] = $e->getMessage();
            }
        }
        if ($request->files === [])
            $errors[] = 'Choose at least one file to upload. (If you did, it may be larger than the server allows: ' . MediaStore::Bytes($this->store->MaxBytes()) . '.)';

        if ($request->WantsJson())
            return Response::Json(['ok' => $errors === [], 'error' => implode(' ', $errors), 'files' => $stored], $stored === [] && $errors !== [] ? 422 : 200);

        if ($stored !== [])
            $this->session->Flash($errors === [] ? 'success' : 'warning', count($stored) === 1 ? 'Uploaded “' . $stored[0]['name'] . '”.' . ($errors ? ' ' . implode(' ', $errors) : '') : 'Uploaded ' . count($stored) . ' files.' . ($errors ? ' ' . implode(' ', $errors) : ''));
        else
            $this->session->Flash('danger', implode(' ', $errors));
        return $this->Back($request, $folderId);
    }

    /** A file's description ("alt") and/or display name ("name"; its address doesn't change). */
    public function Update(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $this->JsonGuard($request, $guard);
        $row = $this->media->Find($id);
        if ($row === null)
            return $this->Answer($request, false, 'That file doesn\'t exist anymore.', null);
        if (!$this->MayChange($row))
            return $this->Answer($request, false, self::NOT_YOURS, $this->Folder($row));
        if (isset($request->post['alt']))
            $this->media->SetAlt($id, mb_substr($request->Input('alt'), 0, 255));
        if (isset($request->post['name']))
        {
            $name = mb_substr(trim((string)preg_replace('/[\x00-\x1F\/\\\\]+/u', ' ', $request->Input('name'))), 0, 255);
            if ($name === '')
                return $this->Answer($request, false, 'Give the file a name.', $this->Folder($row));
            $this->media->SetName($id, $name);
        }
        return $this->Answer($request, true, isset($request->post['name']) ? 'Renamed.' : 'Description saved.', $this->Folder($row),
            ['file' => Present::Media($this->media->Find($id), $request)]);
    }

    public function Delete(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $this->JsonGuard($request, $guard);
        $row = $this->media->FindLive($id);
        if ($row === null)
            return $this->Answer($request, false, 'That file doesn\'t exist anymore.', null);
        if (!$this->MayChange($row, 'delete'))
            return $this->Answer($request, false, self::NOT_YOURS, $this->Folder($row));
        $this->media->Bin([$id]);
        return $this->Answer($request, true, "Moved “{$row['original_name']}” to the recycle bin.", $this->Folder($row));
    }

    /**
     * Puts several things in the recycle bin at once: files ("ids") and folders ("folders", with everything inside).
     */
    public function DeleteMany(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $this->JsonGuard($request, $guard);
        [$ids, $refused] = $this->Changeable(self::IdList($request->post['ids'] ?? []), 'delete');
        $folderIds = self::IdList($request->post['folders'] ?? []);
        if ($folderIds !== [] && !$this->auth->Can('media.all'))
            return $this->Answer($request, false, self::NOT_ALLOWED, $this->FolderParam($request->Input('from')));
        if ($refused > 0)
            return $this->Answer($request, false, self::NOT_YOURS, $this->FolderParam($request->Input('from')));
        $files = $this->media->Bin($ids);
        $folders = 0;
        foreach ($folderIds as $id)
        {
            if ($this->folders->Find($id) !== null)
            {
                $this->folders->Delete($id);
                $folders++;
            }
        }
        $what = self::Things($files, $folders);
        return $this->Answer($request, true, $what === '' ? 'Nothing to delete.' : "Moved $what to the recycle bin.", $this->FolderParam($request->Input('from')));
    }

    /**
     * Takes files ("ids") and folders ("folders") out of the recycle bin, back where they were (the top of the
     * library when that folder is gone or still in the bin).
     */
    public function Restore(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $this->JsonGuard($request, $guard);
        if (!$this->auth->Can('media.all'))
            return $this->Answer($request, false, self::NOT_ALLOWED, null);
        $files = 0;
        foreach (self::IdList($request->post['ids'] ?? []) as $id)
        {
            $row = $this->media->Find($id);
            if ($row === null || $row['deleted_at'] === null)
                continue;
            $folder = $row['folder_id'] !== null && $this->folders->Find((int)$row['folder_id']) !== null ? (int)$row['folder_id'] : null;
            $this->media->Restore($id, $folder);
            $files++;
        }
        $folders = 0;
        foreach (self::IdList($request->post['folders'] ?? []) as $id)
        {
            if ($this->folders->FindBinned($id) !== null)
            {
                $this->folders->Restore($id);
                $folders++;
            }
        }
        $what = self::Things($files, $folders);
        return $this->Answer($request, $what !== '', $what === '' ? 'Nothing to restore: it isn\'t in the bin anymore.' : "Restored $what.", null, ['bin' => true]);
    }

    /**
     * Deletes for good: files ("ids") and folders ("folders", with everything inside) from the recycle bin, or the
     * whole bin ("all" = 1). Their files are removed from the server: pages using them lose them.
     */
    public function Purge(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $this->JsonGuard($request, $guard);
        if (!Roles::Allows($this->auth->User(), 'media', 'delete'))
            return $this->Answer($request, false, self::NOT_ALLOWED, null);
        if ($request->Input('all') === '1')
        {
            $folderIds = $this->folders->AllBinned();
            $fileRows = $this->media->AllBinned();
        }
        else
        {
            $folderIds = [];
            foreach (self::IdList($request->post['folders'] ?? []) as $id)
                if ($this->folders->FindBinned($id) !== null)
                    array_push($folderIds, ...$this->folders->AllInside($id));
            $fileRows = [];
            foreach (self::IdList($request->post['ids'] ?? []) as $id)
                if (($row = $this->media->Find($id)) !== null && $row['deleted_at'] !== null)
                    $fileRows[] = $row;
        }
        $folderIds = array_values(array_unique($folderIds));
        $gone = [];
        foreach ([...$fileRows, ...$this->media->InFolders($folderIds)] as $row)
        {
            if (isset($gone[$row['id']]))
                continue;
            $gone[$row['id']] = true;
            $this->DeleteFile($row);
        }
        $this->folders->Purge($folderIds);
        $what = self::Things(count($gone), count($folderIds));
        return $this->Answer($request, true, $what === '' ? 'The bin is already empty.' : "Deleted $what for good.", null, ['bin' => true]);
    }

    /**
     * Optimises images (ids, or one id): re-saved as format (keep | jpeg | webp | png) at a quality, no wider than
     * max. A new format gives the file a new address; links to it in articles, pages and settings follow. Its
     * smaller copies are made again. Authors only their own files.
     */
    public function Optimise(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $this->JsonGuard($request, $guard);
        if (!$this->auth->Can('media.upload'))
            return $this->Answer($request, false, self::NOT_ALLOWED, null);
        [$ids, $refused] = $this->Changeable(self::IdList($request->post['ids'] ?? []));
        if ($ids === [] && $refused > 0)
            return $this->Answer($request, false, self::NOT_YOURS, null);
        $options = Images::Options($request->post);
        $done = 0;
        $same = 0;
        $skipped = 0;
        $before = 0;
        $after = 0;
        $files = [];
        foreach ($ids as $id)
        {
            $row = $this->media->Find($id);
            if ($row === null || $row['deleted_at'] !== null || !Images::CanRead($row['mime']))
            {
                $skipped++;
                continue;
            }
            $result = $this->store->Optimised(['path' => $row['path'], 'mime' => $row['mime'], 'size' => (int)$row['size']], $options);
            if ($result === null)
            {
                $same++;
                continue;
            }
            $this->store->RemoveVariants($row['variants']);
            $variants = $this->store->MakeVariants($result['path'], $result['mime']);
            $this->media->Replace($id, $result['path'], $result['mime'], $result['size'], $result['width'], $result['height'], $variants);
            if ($result['replaced'] !== null)
                $this->media->RewriteReferences($result['replaced'], $result['path']);
            $before += (int)$row['size'];
            $after += $result['size'];
            $done++;
            $files[] = Present::Media($this->media->Find($id), $request);
        }
        $message = $done === 0 ? 'Nothing got smaller' . ($same > 0 ? ': ' . ($same === 1 ? 'it\'s' : 'they\'re') . ' already as small as those settings make ' . ($same === 1 ? 'it' : 'them') : '') . '.'
            : 'Optimised ' . ($done === 1 ? '1 image' : "$done images") . ': ' . MediaStore::Bytes($before) . ' → ' . MediaStore::Bytes($after) . '.'
                . ($same > 0 ? " $same already as small as it gets." : '');
        if ($skipped > 0)
            $message .= ' ' . ($skipped === 1 ? '1 file isn\'t' : "$skipped files aren't") . ' an image xepress can optimise.';
        if ($refused > 0)
            $message .= ' ' . self::NOT_YOURS;
        return $this->Answer($request, true, $message, null, ['files' => $files, 'optimised' => $done]);
    }

    /** "2 files and 1 folder" ('' for nothing) */
    private static function Things(int $files, int $folders): string
    {
        return implode(' and ', array_filter([$files ? ($files === 1 ? '1 file' : "$files files") : '', $folders ? ($folders === 1 ? '1 folder' : "$folders folders") : '']));
    }

    // region Folders

    public function CreateFolder(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $this->JsonGuard($request, $guard);
        if (!$this->auth->Can('media.upload'))
            return $this->Answer($request, false, self::NOT_ALLOWED, null);
        $parent = $this->FolderParam($request->Input('parent'));
        $parent = $parent !== null && $this->folders->Find($parent) !== null ? $parent : null;
        try
        {
            $id = $this->folders->Create($request->Input('name'), $parent);
            $name = $this->folders->Find($id)['name'];
            return $request->WantsJson()
                ? Response::Json(['ok' => true, 'id' => $id, 'name' => $name])
                : $this->Answer($request, true, "Made the folder “{$name}”.", $id);
        }
        catch (\InvalidArgumentException $e)
        {
            return $this->Answer($request, false, $e->getMessage(), $parent);
        }
    }

    /** Renames a folder ("name") and/or moves it into another ("parent"; empty = the top). */
    public function UpdateFolder(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $this->JsonGuard($request, $guard);
        if (!$this->auth->Can('media.all'))
            return $this->Answer($request, false, self::NOT_ALLOWED, null);
        try
        {
            if (isset($request->post['name']))
                $this->folders->Rename($id, $request->Input('name'));
            if (isset($request->post['parent']))
                $this->folders->Move($id, $this->FolderParam($request->Input('parent')));
            return $this->Answer($request, true, 'Saved the folder.', $id);
        }
        catch (\InvalidArgumentException $e)
        {
            return $this->Answer($request, false, $e->getMessage(), $id);
        }
    }

    public function DeleteFolder(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $this->JsonGuard($request, $guard);
        if (!Roles::Allows($this->auth->User(), 'media', 'delete'))
            return $this->Answer($request, false, self::NOT_ALLOWED, null);
        $folder = $this->folders->Find($id);
        if ($folder === null)
            return $this->Answer($request, false, 'That folder doesn\'t exist anymore.', null);
        $this->folders->Delete($id);
        return $this->Answer($request, true, "Moved the folder “{$folder['name']}” and everything in it to the recycle bin.", $folder['parent_id']);
    }

    /**
     * Moves files ("ids") and folders ("folders") into a folder ("folder"; empty = the top of the library). A folder
     * can't go into itself or a folder inside it; those are skipped and said.
     */
    public function Move(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $this->JsonGuard($request, $guard);
        $target = $this->FolderParam($request->Input('folder'));
        if ($target !== null && $this->folders->Find($target) === null)
            return $this->Answer($request, false, 'That folder doesn\'t exist anymore.', null);

        [$ids, $refused] = $this->Changeable(self::IdList($request->post['ids'] ?? []));
        $folderIds = self::IdList($request->post['folders'] ?? []);
        if ($refused > 0 || ($folderIds !== [] && !$this->auth->Can('media.all')))
            return $this->Answer($request, false, $refused > 0 ? self::NOT_YOURS : self::NOT_ALLOWED, $this->FolderParam($request->Input('from')));
        $moved = $this->media->MoveTo($ids, $target);
        $problems = [];
        foreach ($folderIds as $id)
        {
            $folder = $this->folders->Find($id);
            if ($folder === null || $folder['parent_id'] === $target)
                continue;
            try
            {
                $this->folders->Move($id, $target);
                $moved++;
            }
            catch (\InvalidArgumentException $e)
            {
                $problems[] = "“{$folder['name']}”: " . $e->getMessage();
            }
        }
        $name = $target === null ? 'the top of the library' : '“' . $this->folders->Find($target)['name'] . '”';
        $message = ($moved === 0 ? 'Nothing moved.' : ($moved === 1 ? 'Moved 1 item' : "Moved $moved items") . " to $name.") . ($problems ? ' ' . implode(' ', $problems) : '');
        return $this->Answer($request, $problems === [] && $moved > 0, $message, $this->FolderParam($request->Input('from')), ['moved' => $moved]);
    }

    // endregion

    // region Helpers

    private const NOT_ALLOWED = 'Your role can\'t do that in the media library.';
    private const NOT_YOURS = 'You can only change files you uploaded.';

    private function Me(): int
    {
        return (int)($this->auth->User()['id'] ?? 0);
    }

    /** Whether this person may change (or $action delete) a file: everyone's, or the ones they uploaded (the role's scope). */
    private function MayChange(array $row, string $action = 'update'): bool
    {
        return Roles::Allows($this->auth->User(), 'media', $action, $row['uploaded_by'] === null ? null : (int)$row['uploaded_by']);
    }

    /** @return array{0: int[], 1: int} the ids this person may change, and how many they may not */
    private function Changeable(array $ids, string $action = 'update'): array
    {
        $ok = [];
        foreach ($ids as $id)
            if (($row = $this->media->Find($id)) !== null && $this->MayChange($row, $action))
                $ok[] = $id;
        return [$ok, count($ids) - count($ok)];
    }

    private function DeleteFile(array $row): void
    {
        $this->media->Delete((int)$row['id']);
        $this->store->RemoveMedia($row);
    }

    /** JSON for the file manager, else a flash message and a redirect to $folder. */
    private function Answer(Request $request, bool $ok, string $message, ?int $folder, array $extra = []): Response
    {
        if ($request->WantsJson())
            return Response::Json(['ok' => $ok, 'message' => $message, 'error' => $ok ? null : $message] + $extra, $ok || isset($extra['moved']) ? 200 : 422);
        $this->session->Flash($ok ? 'success' : (isset($extra['moved']) && $extra['moved'] > 0 ? 'warning' : 'danger'), $message);
        if (!empty($extra['bin']))
            return Response::Redirect($request->Url('/admin/media') . '?bin=1');
        return $this->Back($request, $folder);
    }

    private function JsonGuard(Request $request, Response $guard): Response
    {
        return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => $guard->status === 419 ? 'Your session expired: reload the page.' : 'Please sign in again.'], 403) : $guard;
    }

    private function Folder(array $row): ?int
    {
        return $row['folder_id'] === null ? null : (int)$row['folder_id'];
    }

    /** @return int[] from "1,2,3" or ["1", "2"] */
    private static function IdList(mixed $value): array
    {
        $list = is_array($value) ? $value : explode(',', (string)$value);
        return array_values(array_unique(array_filter(array_map('intval', $list), fn(int $id) => $id > 0)));
    }

    private function FolderParam(string $value): ?int
    {
        return ctype_digit($value) && (int)$value > 0 ? (int)$value : null;
    }

    private function Back(Request $request, ?int $folder): Response
    {
        return Response::Redirect($request->Url('/admin/media') . ($folder === null ? '' : "?folder=$folder"));
    }

    private function Guard(Request $request, bool $post = false): ?Response
    {
        if ($this->auth->User() === null)
            return Response::Redirect($request->Url('/admin/login'));
        if ($post && !$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        return null;
    }

    // endregion
}
