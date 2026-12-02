Every picture in an article, every cover image, every banner and every downloadable PDF lives in the **media library**. It's one place for all your files, shared by the article editor, the page editor, the theme's settings and the layout's blocks. This article covers what the library holds, how files get in, and what xepress does to keep them safe and their addresses stable. The next article, [Folders, and the file manager](article:media-folders), covers organising them.

## What you can upload

The library accepts the kinds of files a website actually uses:

- **Images**: JPEG, PNG, GIF, WebP and AVIF.
- **Documents**: PDF, Word (`.doc`, `.docx`), Excel (`.xls`, `.xlsx`), PowerPoint (`.ppt`, `.pptx`), OpenDocument text and spreadsheets, plain text and CSV.
- **Audio and video**: MP3, OGG, WAV, MP4 and WebM.
- **Archives**: ZIP.

xepress decides what a file is from **its contents**, not its name. A program renamed to `holiday.jpg` is recognised for what it is and refused. Every saved file also gets the extension that matches its real type, so the web server always sends it as what it is. Above all, nothing you upload can ever be run as code. This is one of the quiet safety rules described in [How xepress keeps a site safe](article:how-xepress-keeps-a-site-safe).

### How large

The Media page shows the largest file the server accepts. xepress asks PHP for 32 MB. If you see 2 MB, the server's PHP settings are overriding it. [Installing xepress on a server](article:installing-xepress-on-a-server) shows how to fix that.

## Getting files in

- **Media → Upload** (or drop files anywhere on the Media page) uploads into the folder you're looking at. Several at once is fine.
- **In the editor**, drag pictures onto the text or paste a screenshot. They're uploaded and inserted where the cursor is.
- **Any image picker** (cover image, theme banner, image block, a component's image) opens the library with an upload button of its own.

## Where files are stored

On disk, uploads go to `public/uploads/<year>/<month>/`, named after the original file plus a short random suffix: `lisbon-tram-3fa9c1.jpg`. The suffix means two uploads called `photo.jpg` never overwrite each other, and an address can't be guessed from a file name.

That address never changes. Folders in the library are **virtual**: filing a picture in *Travel › Portugal* changes how the library shows it, not where it lives. So moving files around never breaks a picture in an old article. The next article explains why that design was chosen.

## A file's details

Select a file to see its details beside the list:

- a preview (for images) and its size in pixels;
- its kind, its size on disk and when it was uploaded;
- its **address**, with a **Copy** button, to paste anywhere;
- a **Description** for images (their alternative text): what screen readers say and browsers show when a picture can't load. Set it once here, and the editor fills it in each time you insert the picture;
- **Open ↗** and **Download**;
- **Rename**: the name shown in the library and used for download links. The address doesn't change;
- **Delete** (to the recycle bin).

To move a file into another folder, drag it there or cut and paste it (see the next article).

## Deleting and the recycle bin

Deleting a file or a folder moves it to the **🗑 Recycle bin**, at the bottom of the folder tree. Nothing is removed from the server yet: the files keep their addresses, so articles that use them still show them, and you can **Restore** anything back to where it was.

In the bin you can:

- **open a deleted folder** to see what was in it (read-only);
- **Restore** files and folders. A folder comes back with everything that went in with it. If its old place is gone, or a folder with the same name is there now, it comes back at the top of the library, or with " (2)" after its name;
- **Delete forever** the ones you pick, or **Empty the recycle bin**. This removes the files from the server and can't be undone. Articles that used them will then show a broken picture, because xepress doesn't track where every file is used.

Deleted files don't count in the library's totals or show up in searches and pickers, but they still take disk space until the bin is emptied.

## Pictures and performance

xepress serves pictures **as you uploaded them**. It doesn't make thumbnails or other sizes yet (that's on the roadmap), so a 6000-pixel photo straight from a camera reaches every visitor at full size. Until then, a little care goes a long way:

- **Resize before uploading.** 2000 pixels on the long side is plenty for a full-width picture, and 1200 for one in the text.
- **Use the right format.** JPEG or WebP for photos, PNG for screenshots and drawings with flat colour, and AVIF if you know your visitors' browsers support it.
- **Compress.** Most photo tools have an "export for web" option, and an online squeezer can halve a file's size with no visible difference.

The editor already inserts pictures at most 800 pixels wide in the text, which keeps the page's layout steady even when the file is large.

## The library in content files

When you [Importing and exporting content](article:importing-and-exporting-content) as a `.zip`, the files your articles, pages and theme use travel inside it, with their alternative text. Importing puts them back in the library and rewrites every reference to the new address. A site moved this way arrives with its pictures intact.

Next: [Folders, and the file manager](article:media-folders).
