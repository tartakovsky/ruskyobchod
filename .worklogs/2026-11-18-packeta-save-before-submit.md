# Packeta parameter save before submission

Order 11704 exposed a regression in the custom review screen: it removes
woocommerce-order-actions, so there is no Update button. Packeta's Submit link
is a GET navigation and does not submit changed metabox inputs. The prior
1 kg value therefore reached Packeta even when the operator entered 3 kg.

Changed only rusky-packeta-admin-assist.php. Added a focused Save weight button
using Packeta's existing authenticated, validated save-modal REST endpoint.
Submission waits for that save and verifies the returned weight and carrier
validation before navigating. Errors fail closed. Inputs are temporarily disabled
and duplicate clicks ignored during saving. The original GET link is removed
from href to prevent an Open in new tab bypass. Existing shipments are untouched.
Unsaved pickup-point changes are blocked because save-modal does not persist them.

Verification:

- Browser fixture exercised save-before-navigation, explicit save, decimal comma,
  invalid input, network failure with retry, returned-weight mismatch, carrier
  validation failure, double-click protection, and pickup-point mismatch.
- Final source also verified new-tab bypass protection and retention of the
  original submission URL.
- Live disposable order 11706: initial weight 1, entered 3, clicked deployed
  Save weight, received server success, reloaded and observed 3. No shipment
  was submitted. Fixture and packetery row were permanently deleted afterward.
- The first fixture render lacked order items and triggered the existing
  Review::create guard, producing a WordPress recovery email. Completed the
  fixture with one product and positive total before testing; no runtime-code
  change was necessary for that fixture error.
- Hostinger PHP 8.2 syntax passed; homepage and login returned HTTP 200.
- Customer order 11704 remains shipment Z4634058107; no further shipment changes.

Live file was backed up before deployment at
/home/u595644545/backups/packeta-save-20261118/before.php.
The final file was syntax checked outside the webroot then copied into place.
Work was isolated in a worktree based on freshly fetched origin/main, preserving
unrelated changes in the primary working tree.

Operator correction procedure: docs/packeta-corrections.md. Contact/address editor
in the custom review UI is still absent; this change only repairs parcel parameter
saving. Submitted parcels require correction in the carrier account or a verified
cancel-and-reissue before handover; changing local fields alone is insufficient.

## Follow-up: automatic save only

Removed the separate Save weight button at the user's request. The only required
action is Submit to Packeta: it persists the entered weight before submission.
Updated operator instructions. Verified the final browser code has no save button,
waits for a successful 3 kg save before one navigation despite double-clicking,
and blocks submission/restores inputs on network failure. PHP syntax passed and
the final file was deployed using the same backed-up deployment path.
