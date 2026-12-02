A library of twenty files needs no organising. A library of two thousand does. xepress's media library works like the file manager on your computer: folders inside folders, a tree on the side, an address bar, icons or a details list, drag and drop, cut and paste, right-click menus and keyboard shortcuts. If you've used Windows Explorer or the macOS Finder, you already know how to use it. This article covers how it works, and why its folders are different from the ones on your disk.

## Virtual folders

In xepress, a folder is a label the library keeps in the database, not a directory on the server. A file's place on disk (`public/uploads/2026/11/lisbon-tram-3fa9c1.jpg`) is decided when you upload it and **never changes**. Filing it in *Travel › Portugal* only changes where the library shows it.

This was a deliberate choice. Every picture in every article is an address. If folders were real directories, moving a picture into a folder would change its address, and every article showing it would break. With virtual folders:

- **Moving never breaks anything.** Reorganise as often as you like.
- **Renaming a folder is instant**, however many files it holds.
- **Deleting a folder never loses files by accident.** It goes to the recycle bin with everything in it, and can be restored in one click.

The help line under the library says it in one sentence: a file keeps its address wherever it's filed.

## Finding your way

- **The tree**, on the left, shows every folder. Click one to open it, and use the arrows to unfold.
- **The address bar** at the top shows where you are (*Media › Travel › Portugal*). Click any part to go there.
- **Back, forward and up** buttons work like a browser's. **Backspace** goes up a level, and **Alt+←** and **Alt+→** go back and forward.
- **Search** looks through **every folder** by file name as you type. **Escape** clears it.
- **Icons or details**: the view buttons switch between a grid of thumbnails and a list with columns. In the list, click a column (name, kind, size, date) to sort by it, and click again to reverse. The library remembers your view and sort.

## Organising

- **New folder** (or **Ctrl+Shift+N**) makes a folder inside the current one, with its name ready to type. Press Enter to keep it, or Escape to cancel.
- **Rename** a file or folder with **F2**, or from the right-click menu.
- **Move** files and folders by **dragging** them onto a folder, in the main area or in the tree. Or **cut** them (**Ctrl+X**), open the destination and **paste** (**Ctrl+V**). A cut item is shown faded until you paste. Escape cancels.
- **Delete** with the **Delete** key or the menu. Files and folders go to the **🗑 Recycle bin** (a folder with everything in it), where you can restore them or delete them for good (see [The media library](article:the-media-library)). You can also drag things onto the Recycle bin in the tree.
- **Upload** into the current folder with the Upload button, or by dropping files from your computer onto the page.

## Selecting

| Action | How |
|---|---|
| Select one | click it |
| Add to the selection, or take out | Ctrl+click (⌘+click on a Mac) |
| Select a range | click one, Shift+click another |
| Select by dragging | drag a box from an empty spot |
| Select everything here | Ctrl+A |
| Clear the selection | Escape, or click an empty spot |

With several items selected, drag any of them to move them all, or use the menu to cut or delete them together.

## The keyboard

The whole library works without a mouse. Arrow keys move between items (in the grid, up and down move by a row), **Home** and **End** jump to the first and last, **Enter** opens a folder or shows a file, and the shortcuts above do the rest. Right-click menus can be walked with the arrow keys too.

## Right-click menus

Right-click on:

- **a file**: open in a new tab, download, copy its link, rename, cut, delete;
- **a folder**: open, new folder inside, rename, cut, delete;
- **an empty spot**: new folder, paste into this folder, upload files;
- **something in the recycle bin**: open, restore, delete forever; an empty spot there offers **Empty the recycle bin**.

Each menu shows its keyboard shortcut beside the action, so the menus teach you the keys.

## Choosing a file from elsewhere

Every image picker in the admin (the editor's **Media** button, the cover image, theme settings, blocks, components) opens this same file manager in a window. Browse, search or upload, and double-click (or select and press **Choose**) to use a file. Your folders work everywhere.

## Ideas for organising

- **By topic** (*Travel*, *Recipes*, *Portraits*) suits a personal site.
- **By article or project** (*2026 · Lisbon trip*) keeps everything one piece uses together.
- **By kind** (*Logos*, *Banners*, *Downloads*) suits a site whose theme and pages use the same files again and again.

Whatever you choose, you can change your mind later without breaking a thing.

Next chapter: [Appearance](category:xepress-appearance), starting with [Choosing and customizing a theme](article:themes-and-customizing).
