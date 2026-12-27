# The browser add-on, as ITFlow hands it out

Agents get the ITFlow add-on from **Account > Security > Browser add-on**, in the browser they want it in. What it offers there is set by what is in this folder and by two addresses in `functions/browser_addon.php`. With nothing here and no addresses, it offers nothing, and an add-on installed some other way still connects.

## Firefox - from ITFlow itself

Firefox installs an add-on from any website once Mozilla has signed it. Put the signed file here as:

    browser_addon/itflow-browser-addon.xpi

ITFlow reads the version out of it, offers it on that page, and tells each connected Firefox, which offers its agent the update. An unsigned file, or another add-on's, is ignored.

To sign a version, in the add-on's own folder, with a key from https://addons.mozilla.org/developers/addon/api/key/:

    npx web-ext sign --channel=unlisted --api-key=YOUR_KEY --api-secret=YOUR_SECRET

The signed file lands in `web-ext-artifacts/`. Raise `version` in the add-on's `manifest.json` first - Mozilla signs each version once. The add-on's ID belongs to the account that signs it first, so sign it with the ITFlow project's.

## Chrome and Edge - from their stores

On Windows and macOS, Chrome and Edge only take add-ons from a store, which also keeps them up to date. Upload the same zip to the Chrome Web Store (unlisted, for those with the link) and put the listing's address in `BROWSER_ADDON_CHROME_STORE`. Edge installs from there too; with a listing of its own in Edge Add-ons, put that in `BROWSER_ADDON_EDGE_STORE`.
