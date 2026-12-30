# Release signing plan — read before building a public APK

## Where we are

Shipped APKs so far are signed with a **debug certificate**
(`CN=Android Debug, O=Nur al-Sadaqa, C=DZ`) whose keystore
(`android/build/debug.keystore`) has the well-known default passwords.
Anyone who obtains that keystore file could sign a malicious "update"
that existing installs would accept as genuine. Scanners and Play also
distrust debug certs. This must change — carefully, because changing the
signing cert has a real cost for existing sideloaded installs (below).

**Never** commit, upload, share or publish any keystore (debug or
release), its passwords, or a `config.php`. Passwords are typed by the
owner at build time only; nothing in this repo stores them.

## The honest migration problem

Android only accepts an in-place update if the new APK is signed with
the **same certificate** (or a valid rotation lineage, below). So:

- **Sideloaded installs (current users):** switching straight from the
  debug cert to a new release cert **breaks in-place update**. Users
  must uninstall the old app and install the new one. Uninstalling
  **deletes on-device progress** (guest progress, settings, cached
  account) unless the user first exports progress (Account → Export)
  or has an account with synced progress and signs back in. Prayer
  notification schedules are also reset. This is a one-time pain, but
  it is real — announce it clearly, with export instructions, *before*
  shipping the re-signed build. There is no way around it for pure
  sideloading with a brand-new unrelated key.
- **APK Signature Scheme v3 key rotation:** Android 9+ (API 28+) supports
  rotating to a new signing key *if* the old key signs a lineage
  (`apksigner rotate`) and every subsequent APK carries that lineage.
  Our minSdk is 24, so API 24–27 devices cannot use rotation at all,
  and rotation requires the old (debug) key to remain available to
  produce the lineage — the very key we want to retire because its
  passwords are public defaults. Rotation also does not help if the
  debug keystore has already leaked. Treat rotation as a possible
  bridge for API 28+ sideloads, not a clean fix, and only with the
  lineage file backed up like a keystore.
- **Google Play App Signing:** if/when the app goes to Play, Google
  holds the app signing key and you upload with an upload key. Play
  supports an **app signing key upgrade** for new installs while old
  installs keep updating under the old key — Play manages the split.
  But Play will not accept a debug-signed first upload as a normal
  release, and sideloaded users outside Play still face the
  uninstall/reinstall break. Play is the long-term home (also fixes
  Play Protect warnings); it does not retro-fix sideloads.

## Recommended path

1. **Generate the release keystore yourself, offline** (script below),
   on your own PC. Back it up in two places you control (e.g. encrypted
   USB + password manager attachment). Losing it = losing the ability
   to update the app ever again under that identity.
2. Ship **one clearly-announced transition release** signed with the
   release key: social/site post explaining uninstall → install, export
   progress first (or sign in to sync), same package name, higher
   versionCode. Keep the debug-signed APK available on the site during
   the transition for anyone who cannot switch yet, labelled honestly.
3. Publish the **signing-cert SHA-256 fingerprint + APK SHA-256** on
   nuralsadaqa.com (download section) and in every release post, so
   anyone can verify the file they got is the file you shipped.
4. Then pursue Play (Play App Signing with the release key as upload
   key or a Play-managed signing key) and/or F-Droid. From the
   transition release onward, never change the signing key again
   except via Play key upgrade / v3 rotation with a backed-up lineage.
5. Delete stray copies of the debug keystore from shared folders/zips;
   treat it as compromised-by-design (public passwords). It must never
   sign anything public again after the transition.

## Owner-run scripts (`tools/`)

- `tools/generate-release-keystore.sh` — **you run this yourself** on
  your PC. It prompts for passwords interactively (never stored,
  never echoed into files), refuses to overwrite an existing keystore,
  and prints the cert fingerprint to publish. Muse does not generate
  or hold this keystore.
- `tools/verify-apk-cert.sh <apk> [other-apk]` — prints signer cert
  SHA-256 + APK SHA-256 (via `apksigner` if available, else
  `keytool -printcert -jarfile`), and with two APKs says whether they
  share a signer (in-place update possible) or not.

`android/build-apk.sh` already supports release signing:
`KEYSTORE=/secure/path/nuralsadaqa-release.keystore KEY_ALIAS=nuralsadaqa`
(passwords prompted by apksigner, never stored). It signs v2+v3, no v1.

## Fingerprint publishing checklist

- [ ] Cert SHA-256 fingerprint on the download page + release post
- [ ] APK SHA-256 next to the download button (server already serves
      `apk.sha256` when the real file is in `public/download/`)
- [ ] Transition instructions (export → uninstall → install → import /
      sign in) in Arabic first, then EN/FR
- [ ] Keystore backed up twice, offline; passwords in a password manager
- [ ] No keystore/password/config in any zip, repo or chat — ever
