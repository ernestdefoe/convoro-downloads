# Downloads — for Convoro

A free, first-party [Convoro](https://convoro.co) extension: a downloads
directory organised into categories, where each download either **links to a
GitHub release / URL** or is an **uploaded file** (`.zip`, `.exe`, …).

- **Categories** — group downloads however you like.
- **GitHub or upload** — paste `owner/repo` (resolves to the latest release) or a
  URL, or upload a file. Uploaded files are stored privately and served through a
  counted route (forced as an attachment, never executed).
- **Download counts** per item.
- **Staff-managed** — adding categories and downloads is gated by the
  `downloads.manage` permission; everyone browses and downloads.

Pages: `/downloads` (directory), `/downloads/{slug}` (detail), `/downloads/manage`
(staff). Max upload size is configurable in the extension settings.

Requires Convoro **≥ 1.39.2**. Installs on demand from the Marketplace.
