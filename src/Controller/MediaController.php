<?php

namespace Xepress\Controller;

use Xepress\Content\MediaStore;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\MediaFolderRepository;
use Xepress\Repository\MediaRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\View\Present;
use Xepress\View\View;

/**
 * Admin → Media: the library of uploaded files, in folders and sub-folders. Folders only organise the library (a
 * file's address never changes), so files can be moved freely. Also answers the pickers (?format=json).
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
    ) {}

    public function Index(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $request->WantsJson() ? Response::Json(['files' => [], 'folders' => [], 'error' => 'Please sign in again.'], 403) : $guard;

        $folderId = $this->FolderParam($request->Query('folder'));
        $folder = $folderId === null ? null : $this->folders->Find($folderId);
        if ($folderId !== null && $folder === null)
            $folderId = null;
        $search = trim($request->Query('q'));
        $imagesOnly = $request->Query('type') === 'images';

        $items = array_map(fn(array $row) => Present::Media($row, $request), $this->media->InFolder($folderId, $imagesOnly, $search));
        $counts = $this->folders->FileCounts();
        $folderView = fn(array $f) => ['id' => $f['id'], 'name' => $f['name'], 'count' => $counts[$f['id']] ?? 0,
            'url' => $request->Url('/admin/media') . '?folder=' . $f['id'], 'subfolders' => count($this->folders->Children($f['id']))];
        $children = $search === '' ? array_map($folderView, $this->folders->Children($folderId)) : [];
        $path = array_map(fn(array $f) => ['id' => $f['id'], 'name' => $f['name'], 'url' => $request->Url('/admin/media') . '?folder=' . $f['id']], $this->folders->Path($folderId));

        if ($request->WantsJson())
            return Response::Json(['files' => $items, 'folders' => $children, 'path' => $path, 'folder' => $folderId]);

        $base = $request->Url('/admin/media');
        $tree = array_map(fn(array $f) => $folderView($f) + ['depth' => $f['depth'], 'path' => $f['path'], 'current' => $f['id'] === $folderId], $this->folders->Tree());
        $totals = $this->media->Totals();
        return $this->view->Render('admin/media', [
            'items' => $items,
            'folders' => $children,
            'tree' => $tree,
            'path' => $path,
            'folder' => $folder === null ? null : ['id' => $folder['id'], 'name' => $folder['name'],
                'renameAction' => "$base/folders/{$folder['id']}", 'deleteAction' => "$base/folders/{$folder['id']}/delete",
                'parentUrl' => $folder['parent_id'] === null ? $base : "$base?folder={$folder['parent_id']}", 'parent' => $folder['parent_id'] ?? ''],
            'folderId' => $folderId ?? '',
            'atTop' => $folderId === null,
            'topCount' => $counts[0] ?? 0,
            'search' => $search,
            'totals' => ['count' => $totals['count'], 'size' => MediaStore::Bytes($totals['bytes'])],
            'maxSize' => MediaStore::Bytes($this->store->MaxBytes()),
            'action' => $base . ($folderId === null ? '' : "?folder=$folderId"),
            'baseUrl' => $base,
            'folderAction' => "$base/folders",
            'moveAction' => "$base/move",
            'folderTargets' => $folder === null ? [] : (function () use ($folder) {
                $inside = $this->folders->Descendants($folder['id']);
                $targets = [['id' => '', 'label' => 'Top of the library', 'selected' => $folder['parent_id'] === null]];
                foreach ($this->folders->Tree() as $f)
                    if (!in_array($f['id'], $inside, true))
                        $targets[] = ['id' => $f['id'], 'label' => str_repeat('— ', $f['depth']) . $f['name'], 'selected' => $f['id'] === $folder['parent_id']];
                return $targets;
            })(),
            'moveTargets' => array_merge([['id' => '', 'label' => 'Top of the library']], array_map(fn(array $f) => ['id' => $f['id'], 'label' => str_repeat('— ', $f['depth']) . $f['name']], $this->folders->Tree())),
        ]);
    }

    /**
     * Uploads one or more files into the folder in ?folder (or the form's "folder"). The media page posts a normal
     * form; the editors post with ?format=json and get the stored files back (with any errors) to insert them.
     */
    public function Upload(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => 'Please sign in again.', 'files' => []], 403) : $guard;

        $folderId = $this->FolderParam($request->Input('folder', $request->Query('folder')));
        if ($folderId !== null && $this->folders->Find($folderId) === null)
            $folderId = null;

        $stored = [];
        $errors = [];
        foreach ($request->files as $file)
        {
            try
            {
                $saved = $this->store->Store($file);
                $id = $this->media->Add($saved['path'], $saved['name'], $saved['mime'], $saved['size'], $saved['width'], $saved['height'], $folderId);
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

    public function Update(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $row = $this->media->Find($id);
        if ($row !== null)
        {
            $this->media->SetAlt($id, mb_substr($request->Input('alt'), 0, 255));
            $this->session->Flash('success', 'Description saved.');
        }
        return $this->Back($request, $row === null || $row['folder_id'] === null ? null : (int)$row['folder_id']);
    }

    public function Delete(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $row = $this->media->Find($id);
        if ($row !== null)
        {
            $this->media->Delete($id);
            $this->store->Remove($row['path']);
            $this->session->Flash('success', "Deleted “{$row['original_name']}”.");
        }
        return $this->Back($request, $row === null || $row['folder_id'] === null ? null : (int)$row['folder_id']);
    }

    // region Folders

    public function CreateFolder(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $parent = $this->FolderParam($request->Input('parent'));
        try
        {
            $id = $this->folders->Create($request->Input('name'), $parent !== null && $this->folders->Find($parent) !== null ? $parent : null);
            $this->session->Flash('success', 'Made the folder “' . $this->folders->Find($id)['name'] . '”.');
            return $this->Back($request, $id);
        }
        catch (\InvalidArgumentException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
            return $this->Back($request, $parent);
        }
    }

    /** Renames a folder ("name") and/or moves it into another ("parent"; empty = the top). */
    public function UpdateFolder(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => 'Please sign in again.'], 403) : $guard;
        try
        {
            if (isset($request->post['name']))
                $this->folders->Rename($id, $request->Input('name'));
            if (isset($request->post['parent']))
                $this->folders->Move($id, $this->FolderParam($request->Input('parent')));
            if ($request->WantsJson())
                return Response::Json(['ok' => true]);
            $this->session->Flash('success', 'Saved the folder.');
        }
        catch (\InvalidArgumentException $e)
        {
            if ($request->WantsJson())
                return Response::Json(['ok' => false, 'error' => $e->getMessage()], 422);
            $this->session->Flash('danger', $e->getMessage());
        }
        return $this->Back($request, $id);
    }

    public function DeleteFolder(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $folder = $this->folders->Find($id);
        if ($folder === null)
            return $this->Back($request, null);
        $this->folders->Delete($id);
        $this->session->Flash('success', "Deleted the folder “{$folder['name']}”. What was in it is now " . ($folder['parent_id'] === null ? 'at the top of the library.' : 'in the folder above.'));
        return $this->Back($request, $folder['parent_id']);
    }

    /** Files ("ids[]", or "ids" comma-separated) into a folder ("folder"; empty = the top). */
    public function Move(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => 'Please sign in again.'], 403) : $guard;
        $ids = $request->post['ids'] ?? [];
        $ids = is_array($ids) ? $ids : explode(',', (string)$ids);
        $folder = $this->FolderParam($request->Input('folder'));
        if ($folder !== null && $this->folders->Find($folder) === null)
            $folder = null;
        $moved = $this->media->MoveTo($ids, $folder);
        if ($request->WantsJson())
            return Response::Json(['ok' => true, 'moved' => $moved]);
        $name = $folder === null ? 'the top of the library' : '“' . $this->folders->Find($folder)['name'] . '”';
        $this->session->Flash($moved > 0 ? 'success' : 'warning', $moved > 0 ? ($moved === 1 ? 'Moved 1 file' : "Moved $moved files") . " to $name." : 'Tick the files to move first.');
        return $this->Back($request, $this->FolderParam($request->Input('from')));
    }

    // endregion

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
}
