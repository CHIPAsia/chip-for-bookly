# Changelog

## 1.0.1 - 2026-12-25

- Security: verify the CHIP `X-Signature` on callback requests against the cached account public key before looking up or retrieving the payment.
- Security: validate the callback purchase id as a bounded string before querying, and return 409 when another delivery is still processing the same purchase so CHIP retries.
- Security: claim the callback lock atomically with `INSERT IGNORE`, release it after processing, and clean up expired lock rows.
- Fixed: handle `cleared` and `settled` as paid, treat unpaid/intermediate CHIP statuses as processing instead of deleting the booking, and only cancel expired payments after `bookly_chip_timeout`.
- Added: standalone regression tests for signature verification, callback locking, and CHIP status mapping.

## 1.0.0 - 2024-04-04

- Initial release.
