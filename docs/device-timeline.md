# Device timeline (2.0 beta)

Open **Devices → a device → Timeline** (`?tab=timeline`). The list shows up to 20 events, newest first, in the console time zone. It uses the existing 15-second device-page poll. It does not create records, enable Monitoring or notifications, change retention, or collect new data. It is a recent view, not a complete audit export.

The viewer needs **Devices → View** and access to this approved, non-deleted device (administrator, owner or device-group access). Each request checks the active account, role, device scope and current agent link again. Losing device access denies the next request. Losing access to a source removes its events from the next rendering. The timeline rows are view data, not public Livewire state.

## Sources and permissions

| Additional access | Stored facts shown |
| --- | --- |
| None | `devices.created_at` is creation of the **record**, including pre-registration or import, not installation. `devices.last_online_at` is the latest recorded sighting, not a transition. |
| Logs → View | `audit_connections.created_at` and `audit_file_transfers.created_at`, for the device as the controlled endpoint (`rustdesk_id`) or controller (`from_peer`). As in the logs, scoped viewers only see outgoing records for a visible target. A missing/blank incoming peer is displayed as a connection attempt. Connection creation may precede authentication. No success, duration or actual disconnect is inferred. |
| Logs → View | `alarm_logs.created_at` for this RustDesk ID, using the client alarm type label (`typ < 100`); no console source. `notification_deliveries.created_at` is a **notification record**, not confirmation of delivery or the time the device changed state. `device:<RustDesk ID>` accepts `device.offline`, `device.online`, `device.pending_approval` and `remote_connection.failure`; `alarm:<id>` accepts `security.alarm` for the 100 most recent matching device alarm IDs. A retry updates the same record. |
| Logs → Manage | `console_audits.created_at` with `target_type=device`, exact RustDesk `target_id` and one of `device.update`, `device.approve`, `device.reject`, `device.enable`, `device.disable`, `device.initiate`, `device.assign`, `device.release-id`, `device.delete`, `device.restore`. An update may be a note edit; the record does not prove a particular setting changed. |
| Monitoring enabled + Monitoring → View | The visible agent currently linked by `agents.device_id`: `last_seen_at` (last report) and `inventory_at` (last inventory received). Neither is a history of samples or hardware changes. |
| Same Monitoring checks + Logs → Manage | `console_audits.created_at` with `target_type=agent` and the linked agent’s exact internal `target_id`: `agent.enroll`, `agent.re-enroll`, `agent.enable`, `agent.disable`, `agent.watch-services`, `agent.issue-ack`, `agent.issue-restore`. These are events of the **currently linked agent**, possibly before this device record existed. The link at that time is unknown. Enrollment is not proof of installation. |

## Limits and omissions

- Device-ID history excludes rows older than the device’s `created_at` when known. IDs can be reused; the underlying logs do not establish physical machine identity. Missing timestamps are skipped. Each event query reads at most 20 candidates, ordered by timestamp then descending row ID. Ties across sources keep a stable display order, not an inferred sequence. Pruning, missing records and malformed references may leave gaps.
- No installation timestamp exists. Agent creation, token issuance, client version, current health, `updated_at`, and gaps between reports are not substituted for installation, enrollment, outages, recoveries or changes. Unlinked agents, historical links, commands, share events, strategy actions, login logs, bulk changes without individual targets and free-text summary matches are omitted.
- Timeline entries contain only a localized label, an icon and a timestamp. No operator or peer identity, IP address, path, note, credential, raw alarm/notification text, audit summary, inventory contents, logs or command output is displayed. Existing individual tabs retain their own permissions and details.
