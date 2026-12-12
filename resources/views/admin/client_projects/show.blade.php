@extends('admin.layouts.app')

@section('heading', $project->name)

@push('head')
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.11/index.global.min.css">
  <link rel="stylesheet" href="{{ asset('css/admin-vehicles.css') }}?v={{ @filemtime(public_path('css/admin-vehicles.css')) ?: time() }}">
@endpush

@section('content')
  @php
    $statusLabels = \App\Models\ClientProject::statusLabels();
    $statusColors = \App\Models\ClientProject::statusColors();
    $isCompleted = $project->isCompleted();
    $isClosed = $project->isClosed();
    $isAccepted = $project->isAccepted();
  @endphp

  {{-- HEADER / STATUS BAR -------------------------------------------------- --}}
  <div class="admin-card cp-header-card">
    <div class="cp-header-layout">
      <div class="cp-header-row cp-header-row--title">
        <div class="cp-header-title-block">
          <h2 class="cp-header-name">
            <span class="cp-header-ref" title="Project reference">{{ $project->referenceCode() }}</span>
            <span class="cp-header-ref-sep" aria-hidden="true"> — </span>
            <span class="cp-inline-title"
                  data-cp-inline-title
                  data-name-url="{{ route('admin.client-projects.name.update', $project) }}">
              <span class="cp-header-project-name cp-inline-title__display"
                    role="button"
                    tabindex="0"
                    title="Click to edit project title">
                <span class="cp-inline-title__text">{{ $project->name }}</span>
                <i class="fa fa-pencil cp-inline-title__icon" aria-hidden="true"></i>
              </span>
              <span class="cp-inline-title__editor" hidden>
                <input type="text"
                       id="cp-inline-title-input"
                       class="admin-input cp-inline-title__input"
                       maxlength="255"
                       value="{{ $project->name }}"
                       aria-label="Project title">
                <button type="button"
                        class="cp-inline-note__btn cp-inline-note__btn--save"
                        data-cp-title-save
                        title="Save title"
                        aria-label="Save title">
                  <i class="fa fa-check" aria-hidden="true"></i>
                </button>
                <button type="button"
                        class="cp-inline-note__btn cp-inline-note__btn--cancel"
                        data-cp-title-cancel
                        title="Cancel"
                        aria-label="Cancel">
                  <i class="fa fa-times" aria-hidden="true"></i>
                </button>
              </span>
            </span>
          </h2>

          <div class="cp-header-badges">
            <span class="cp-billing-type" title="How this project is billed">
              @if ($project->isHourly())
                <i class="fa fa-clock-o" aria-hidden="true"></i> Hourly rate
              @else
                <i class="fa fa-tag" aria-hidden="true"></i> Fixed price
              @endif
            </span>
            @if (filled($project->notes))
              @php
                $notesPreview = \Illuminate\Support\Str::limit(trim((string) $project->notes), 800);
              @endphp
              <span class="cp-notes-popover-wrap">
                <button type="button"
                        class="cp-notes-indicator cp-notes-indicator--btn"
                        id="cp-notes-toggle"
                        aria-expanded="false"
                        aria-controls="cp-notes-popover">
                  <i class="fa fa-sticky-note-o" aria-hidden="true"></i> Notes
                </button>
                <button type="button"
                        class="cp-notes-edit-icon-btn"
                        id="cp-notes-edit-btn"
                        onclick="cpOpenNotesDrawer()"
                        title="Edit notes">
                  <i class="fa fa-pencil" aria-hidden="true"></i>
                </button>
                <div class="cp-notes-popover" id="cp-notes-popover" role="dialog" aria-label="Project notes preview" hidden>
                  <div class="cp-notes-popover-body">{{ $notesPreview }}</div>
                </div>
              </span>
            @else
              <button type="button"
                      class="cp-notes-insert-btn"
                      onclick="cpOpenNotesDrawer()"
                      title="Add internal notes for this project">
                <i class="fa fa-sticky-note-o" aria-hidden="true"></i> Add notes
              </button>
            @endif
          </div>


          <div class="cp-header-client-row">
            @include('admin.partials.client_directory_link', [
              'project' => $project,
              'class' => 'cp-header-client',
            ])
            @if ($project->usesClientSnapshot())
              <span class="cp-header-snapshot admin-form-help">
                <i class="fa fa-lock" aria-hidden="true"></i>
                Snapshot as of completion
                @if ($project->clientSnapshotCapturedLabel())
                  ({{ $project->clientSnapshotCapturedLabel() }})
                @endif
              </span>
            @endif
            @include('admin.client_projects._contacted_via_display', [
              'project' => $project,
              'lineClass' => 'cp-contacted-via-line',
              'compact' => true,
            ])
          </div>
        </div>

        <div class="cp-header-status">
          <span class="cp-badge cp-badge--lg" style="background: {{ $project->statusColor() }}20; color: {{ $project->statusColor() }};">
            {{ $project->statusLabel() }}
          </span>
          <div class="cp-header-status-note"
               id="cp-header-status-note"
               @unless (filled($project->status_note)) hidden @endunless
               title="{{ $project->status_note }}">{{ filled($project->status_note) ? \Illuminate\Support\Str::limit(trim((string) $project->status_note), 80) : '' }}</div>
          @php $quickStatuses = $project->quickStatusOptions(); @endphp
          @if (count($quickStatuses) > 0)
            <div class="cp-quick-status">
              @foreach ($quickStatuses as $qStatus)
                @php
                  $qLabel = $statusLabels[$qStatus] ?? $qStatus;
                  $qColor = $statusColors[$qStatus] ?? '#6b7280';
                @endphp
                <form action="{{ route('admin.client-projects.status.quick', $project) }}" method="post" class="cp-quick-status__form">
                  @csrf
                  <input type="hidden" name="status" value="{{ $qStatus }}">
                  <button type="submit"
                          class="cp-quick-status__btn"
                          style="--qs-color: {{ $qColor }};"
                          title="Quick change to {{ $qLabel }}">
                    <i class="fa fa-arrow-right" aria-hidden="true"></i>
                    {{ $qLabel }}
                  </button>
                </form>
              @endforeach
            </div>
          @endif
          <div class="cp-updated">Updated {{ \App\Models\ClientProject::formatDateTime($project->updated_at) }}</div>
        </div>
      </div>

      @if (filled(trim((string) $project->client_contact_name)) || $project->client_phone || $project->client_email || $project->secondaryClientEmail() || $project->billingClientEmail() || $project->client_address)
        <div class="cp-header-details">
          @if (filled(trim((string) $project->client_contact_name)))
            <div class="cp-header-detail">
              <span class="cp-header-detail__icon" aria-hidden="true"><i class="fa fa-user-o"></i></span>
              <span class="cp-header-detail__body">
                <span class="cp-header-detail__label">Contact</span>
                <span class="cp-header-detail__value">{{ $project->client_contact_name }}</span>
              </span>
            </div>
          @endif
          @if ($project->client_phone)
            <div class="cp-header-detail">
              <span class="cp-header-detail__icon" aria-hidden="true"><i class="fa fa-phone"></i></span>
              <span class="cp-header-detail__body">
                <span class="cp-header-detail__label">Phone</span>
                <span class="cp-header-detail__value">{{ \App\Models\ClientProject::formatPhone($project->client_phone) }}</span>
              </span>
            </div>
          @endif
          @if ($project->client_email)
            <div class="cp-header-detail">
              <span class="cp-header-detail__icon" aria-hidden="true"><i class="fa fa-envelope"></i></span>
              <span class="cp-header-detail__body">
                <span class="cp-header-detail__label">Email</span>
                @include('admin.partials.client_directory_link', [
                  'project' => $project,
                  'label' => $project->client_email,
                  'class' => 'cp-header-detail__value',
                  'fallbackMailto' => true,
                ])
              </span>
            </div>
          @endif
          @if ($project->secondaryClientEmail())
            <div class="cp-header-detail">
              <span class="cp-header-detail__icon" aria-hidden="true"><i class="fa fa-envelope-o"></i></span>
              <span class="cp-header-detail__body">
                <span class="cp-header-detail__label">CC email</span>
                <a class="cp-header-detail__value" href="mailto:{{ $project->secondaryClientEmail() }}" title="Secondary email — CC'd on every client email">{{ $project->secondaryClientEmail() }}</a>
              </span>
            </div>
          @endif
          @if ($project->billingClientEmail())
            <div class="cp-header-detail">
              <span class="cp-header-detail__icon" aria-hidden="true"><i class="fa fa-file-text-o"></i></span>
              <span class="cp-header-detail__body">
                <span class="cp-header-detail__label">Billing email</span>
                <a class="cp-header-detail__value" href="mailto:{{ $project->billingClientEmail() }}" title="Billing email, receives invoices, receipts, and payment reminders">{{ $project->billingClientEmail() }}</a>
              </span>
            </div>
          @endif
          @if ($project->client_address)
            <div class="cp-header-detail cp-header-detail--wide">
              <span class="cp-header-detail__icon" aria-hidden="true"><i class="fa fa-map-marker"></i></span>
              <span class="cp-header-detail__body">
                <span class="cp-header-detail__label">Address</span>
                <a class="cp-header-detail__value"
                   href="https://www.google.com/maps/search/?api=1&query={{ urlencode($project->client_address) }}"
                   target="_blank"
                   rel="noopener noreferrer"
                   title="Open in Google Maps">{{ $project->client_address }}</a>
              </span>
            </div>
          @endif
        </div>
      @endif
    </div>

    {{-- ─── Notes inline edit drawer ──────────────────────────────────────────
         Opens from the "Add notes" or pencil icon buttons. A small slide-over
         panel with a textarea + save (PUT to client-projects.update with the
         required fields included as hidden inputs).
    ──────────────────────────────────────────────────────────────────────── --}}
    <div id="cp-notes-drawer"
         class="cp-nd"
         role="dialog"
         aria-modal="true"
         aria-labelledby="cp-nd-title"
         hidden>
      <div class="cp-nd__overlay" onclick="cpCloseNotesDrawer()"></div>
      <div class="cp-nd__panel">
        <div class="cp-nd__header">
          <h3 class="cp-nd__title" id="cp-nd-title">
            <i class="fa fa-sticky-note-o" aria-hidden="true"></i>
            {{ filled($project->notes) ? 'Edit notes' : 'Add notes' }}
          </h3>
          <button type="button" class="cp-nd__close" onclick="cpCloseNotesDrawer()" aria-label="Close">
            <i class="fa fa-times" aria-hidden="true"></i>
          </button>
        </div>

        <form action="{{ route('admin.client-projects.update', $project) }}"
              method="post"
              class="cp-nd__form"
              id="cp-nd-form">
          @csrf
          @method('PUT')
          {{-- Required by the controller (same pattern as the schedule partial form) --}}
          <input type="hidden" name="name"         value="{{ $project->name }}">
          <input type="hidden" name="client_name"  value="{{ $project->client_name }}">

          <div class="cp-nd__body">
            <label class="cp-nd__label" for="cp-nd-textarea">
              Internal notes
              <span class="cp-nd__label-hint">Not visible to the client.</span>
            </label>
            <textarea id="cp-nd-textarea"
                      name="notes"
                      class="admin-input cp-nd__textarea"
                      rows="10"
                      maxlength="5000"
                      placeholder="Add any internal notes about this project, scope details, client preferences, reminders…">{{ old('notes', $project->notes) }}</textarea>
            <p class="admin-form-help cp-nd__char-hint" id="cp-nd-char-hint"></p>
          </div>

          <div class="cp-nd__footer">
            <button type="submit" class="admin-btn admin-btn--primary admin-btn--sm" id="cp-nd-save">
              <i class="fa fa-save" aria-hidden="true"></i> Save notes
            </button>
            <button type="button" class="admin-btn admin-btn--ghost admin-btn--sm" onclick="cpCloseNotesDrawer()">
              Cancel
            </button>
            @if (filled($project->notes))
              {{-- Clear notes option --}}
              <button type="button"
                      class="admin-btn admin-btn--ghost admin-btn--sm cp-nd__clear-btn"
                      id="cp-nd-clear"
                      title="Remove all notes from this project">
                <i class="fa fa-trash-o" aria-hidden="true"></i> Clear
              </button>
            @endif
          </div>
        </form>
      </div>
    </div>

    <style>
      /* ── Notes edit icon button (pencil, beside the Notes badge) ──────── */
      .cp-notes-edit-icon-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 24px;
        height: 24px;
        background: none;
        border: 1px solid transparent;
        border-radius: 5px;
        color: var(--admin-muted);
        cursor: pointer;
        font-size: 11px;
        padding: 0;
        margin-left: 2px;
        vertical-align: middle;
        transition: background 0.15s, color 0.15s, border-color 0.15s;
      }
      .cp-notes-edit-icon-btn:hover {
        background: var(--admin-surface-hover);
        border-color: var(--admin-border);
        color: var(--admin-primary);
      }

      /* ── "Add notes" insert button ────────────────────────────────────── */
      .cp-notes-insert-btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        background: none;
        border: 1px dashed var(--admin-border);
        border-radius: 6px;
        padding: 3px 9px;
        font-size: 12px;
        color: var(--admin-muted);
        cursor: pointer;
        transition: background 0.15s, color 0.15s, border-color 0.15s;
      }
      .cp-notes-insert-btn:hover {
        background: var(--admin-primary-soft);
        border-color: var(--admin-primary);
        color: var(--admin-primary);
      }

      /* ── Notes drawer shell ───────────────────────────────────────────── */
      .cp-nd {
        position: fixed;
        inset: 0;
        z-index: 1060;
        display: flex;
        justify-content: flex-end;
      }
      .cp-nd[hidden]   { display: none; }
      .cp-nd.is-open   { display: flex; }

      .cp-nd__overlay {
        position: absolute;
        inset: 0;
        background: rgba(15, 23, 42, 0.45);
        cursor: pointer;
        animation: cpNdFade 0.16s ease;
      }

      .cp-nd__panel {
        position: relative;
        width: min(480px, 100vw);
        height: 100%;
        background: var(--admin-surface);
        color: var(--admin-text);
        display: flex;
        flex-direction: column;
        box-shadow: var(--admin-shadow-lg, -4px 0 28px rgba(0,0,0,0.16));
        animation: cpNdSlide 0.2s cubic-bezier(.22,.68,0,1.2);
      }

      @keyframes cpNdFade  { from { opacity:0; } to { opacity:1; } }
      @keyframes cpNdSlide { from { transform: translateX(100%); } to { transform: translateX(0); } }

      .cp-nd__header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 18px 20px 14px;
        border-bottom: 1px solid var(--admin-border);
        flex-shrink: 0;
      }
      .cp-nd__title {
        margin: 0;
        font-size: 17px;
        font-weight: 700;
        color: var(--admin-heading);
        display: flex;
        align-items: center;
        gap: 8px;
      }
      .cp-nd__close {
        background: none;
        border: 1px solid var(--admin-border);
        border-radius: 6px;
        width: 30px;
        height: 30px;
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        color: var(--admin-muted);
        font-size: 13px;
        flex-shrink: 0;
        transition: background 0.12s, color 0.12s;
      }
      .cp-nd__close:hover { background: var(--admin-surface-hover); color: var(--admin-heading); }

      .cp-nd__form   { display: flex; flex-direction: column; flex: 1 1 0; min-height: 0; }
      .cp-nd__body   { flex: 1 1 0; overflow-y: auto; padding: 20px; display: flex; flex-direction: column; gap: 8px; }

      .cp-nd__label {
        font-size: 13px;
        font-weight: 600;
        color: var(--admin-heading);
        display: flex;
        flex-direction: column;
        gap: 2px;
      }
      .cp-nd__label-hint {
        font-size: 11px;
        font-weight: 400;
        color: var(--admin-muted);
      }

      .cp-nd__textarea {
        width: 100%;
        resize: vertical;
        min-height: 180px;
        font-size: 14px;
        line-height: 1.6;
        color: var(--admin-text);
        background: var(--admin-input-bg);
        border-color: var(--admin-border-strong);
        box-sizing: border-box;
      }
      .cp-nd__textarea::placeholder {
        color: var(--admin-muted);
        opacity: 1;
      }
      .cp-nd__char-hint {
        font-size: 11px;
        color: var(--admin-muted);
        text-align: right;
        margin: 0;
      }

      .cp-nd__footer {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        align-items: center;
        padding: 14px 20px;
        border-top: 1px solid var(--admin-border);
        flex-shrink: 0;
        background: var(--admin-surface);
      }
      .cp-nd__clear-btn {
        margin-left: auto;
        color: var(--admin-danger) !important;
        border-color: var(--admin-danger) !important;
      }
      .cp-nd__clear-btn:hover { background: var(--admin-danger-soft) !important; }
    </style>

    <script>
      (function () {
        var drawer   = document.getElementById('cp-notes-drawer');
        var textarea = document.getElementById('cp-nd-textarea');
        var charHint = document.getElementById('cp-nd-char-hint');
        var clearBtn = document.getElementById('cp-nd-clear');
        var MAX      = 5000;

        function updateCharHint() {
          if (!textarea || !charHint) return;
          var remaining = MAX - textarea.value.length;
          charHint.textContent = remaining + ' characters remaining';
        }

        window.cpOpenNotesDrawer = function () {
          if (!drawer) return;
          drawer.removeAttribute('hidden');
          drawer.classList.add('is-open');
          document.body.style.overflow = 'hidden';
          if (textarea) {
            textarea.focus();
            textarea.setSelectionRange(textarea.value.length, textarea.value.length);
          }
          updateCharHint();
        };

        window.cpCloseNotesDrawer = function () {
          if (!drawer) return;
          drawer.classList.remove('is-open');
          drawer.setAttribute('hidden', '');
          document.body.style.overflow = '';
        };

        // Character counter
        if (textarea) {
          textarea.addEventListener('input', updateCharHint);
          updateCharHint();
        }

        // Clear button: wipe textarea content before submit
        if (clearBtn) {
          clearBtn.addEventListener('click', function () {
            if (!confirm('Remove all notes from this project?')) return;
            if (textarea) textarea.value = '';
            var form = document.getElementById('cp-nd-form');
            if (form) form.submit();
          });
        }

        // Escape key closes
        document.addEventListener('keydown', function (e) {
          if (e.key === 'Escape' && drawer && !drawer.hidden) {
            cpCloseNotesDrawer();
          }
        });
      })();
    </script>

    @if ($project->photos->isNotEmpty() || $project->documentLinks->isNotEmpty())
      @include('admin.client_projects._project_photos_gallery', [
        'project' => $project,
        'galleryId' => 'cp-show-project-photos',
        'editable' => false,
      ])
    @endif

    @unless ($isClosed)
      @php
        $initialStatusNote = trim((string) old('note', $project->status_note));
        $hasInitialStatusNote = $initialStatusNote !== '';
      @endphp
      {{-- Status form: label + help on one line, then status select | click-to-edit quick note.
           Status auto-saves on change; quick note saves inline on Enter / blur / check button. --}}
      <form action="{{ route('admin.client-projects.status.update', $project) }}" method="post" class="cp-status-form" id="cp-status-form" data-current-status="{{ $project->status }}">
        @csrf
        <div class="cp-status-form-head">
          <span class="admin-label-with-tip">
            <label for="cp-status-select" class="cp-status-form-label">Change status</label>
            <x-admin.info-tip label="Change status">
              Workflow: Visit required → Visit scheduled → Quote Pending → Quote Sent → Awaiting Client → Proposal Accepted → Pending First Payment → Scheduled → In Progress → Pending Customer → Awaiting Final Payment → Completed. Cancelled is final; rejected projects can be reopened. Time tracking, quotation, contract, invoice, and financials unlock from Proposal Accepted onward. Pending Customer means the project is waiting on the client.
              Status saves on change. Optional note is for this status only.
            </x-admin.info-tip>
          </span>
        </div>
        <div class="cp-status-controls">
          <select id="cp-status-select" name="status" class="admin-input cp-status-select">
            @foreach ($statusLabels as $key => $statusLabel)
              <option value="{{ $key }}" @selected($project->status === $key)>{{ $statusLabel }}</option>
            @endforeach
          </select>
          <div class="cp-inline-note cp-status-inline-note"
               data-cp-show-inline-note
               data-status-url="{{ route('admin.client-projects.status.update', $project) }}"
               data-current-status="{{ $project->status }}">
            <div class="cp-inline-note__display cp-status-inline-note__display"
                 role="button"
                 tabindex="0"
                 title="{{ $hasInitialStatusNote ? $initialStatusNote : 'Click to add a quick note' }}">
              <span class="cp-inline-note__text {{ $hasInitialStatusNote ? '' : 'cp-inline-note__text--empty' }}">{{ $hasInitialStatusNote ? $initialStatusNote : 'No notes' }}</span>
              <i class="fa fa-pencil cp-inline-note__icon" aria-hidden="true"></i>
            </div>
            <div class="cp-inline-note__editor cp-status-inline-note__editor" hidden>
              <input type="text"
                     id="cp-status-note"
                     name="note"
                     class="admin-input cp-inline-note__input cp-status-note"
                     maxlength="2000"
                     value="{{ $initialStatusNote }}"
                     placeholder="Quick note for this status…"
                     aria-label="Quick note for this status"
                     title="Saved with this status. Changing status starts a new note unless you type one as you change.">
              <button type="button"
                      class="cp-inline-note__btn cp-inline-note__btn--save"
                      data-cp-show-note-save
                      title="Save note"
                      aria-label="Save note">
                <i class="fa fa-check" aria-hidden="true"></i>
              </button>
              <button type="button"
                      class="cp-inline-note__btn cp-inline-note__btn--cancel"
                      data-cp-show-note-cancel
                      title="Cancel"
                      aria-label="Cancel">
                <i class="fa fa-times" aria-hidden="true"></i>
              </button>
            </div>
          </div>
        </div>
      </form>

      <div id="cp-cancel-modal" class="cp-status-modal" hidden>
        <div class="cp-status-modal-backdrop" data-cancel-modal-dismiss tabindex="-1" aria-hidden="true"></div>
        <div class="cp-status-modal-panel" role="dialog" aria-modal="true" aria-labelledby="cp-cancel-modal-title">
          <h2 id="cp-cancel-modal-title" class="cp-status-modal-title">Cancel project</h2>
          <p class="cp-status-modal-hint">This will mark the project as <strong>Cancelled</strong>. Please provide a reason — it will be saved in the project history.</p>
          <label for="cp-cancel-reason" class="cp-status-modal-label">Reason for cancelling</label>
          <textarea id="cp-cancel-reason" class="admin-input cp-status-modal-textarea" rows="4" maxlength="2000" required placeholder="e.g. Client went with another contractor"></textarea>
          <div class="cp-status-modal-actions">
            <button type="button" class="admin-btn admin-btn--ghost" data-cancel-modal-dismiss>Keep project active</button>
            <button type="button" class="admin-btn admin-btn--primary" id="cp-cancel-confirm">Confirm cancellation</button>
          </div>
        </div>
      </div>

      <script>
        (function () {
          var form = document.getElementById('cp-status-form');
          if (!form) return;
          var select = form.querySelector('#cp-status-select');
          if (!select) return;

          var cancelledStatus = @json(\App\Models\ClientProject::STATUS_CANCELLED);
          var currentStatus = form.getAttribute('data-current-status');
          var noteInput = document.getElementById('cp-status-note');
          var modal = document.getElementById('cp-cancel-modal');
          var cancelReason = document.getElementById('cp-cancel-reason');
          var confirmBtn = document.getElementById('cp-cancel-confirm');

          form.classList.add('cp-status-form--auto');

          var submitting = false;
          var originalNote = noteInput ? String(noteInput.value || '') : '';

          function submitStatus() {
            if (submitting) return;
            submitting = true;
            select.disabled = true;
            var hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'status';
            hidden.value = select.value;
            form.appendChild(hidden);
            form.submit();
          }

          function openCancelModal() {
            if (!modal || !cancelReason) return;
            cancelReason.value = '';
            modal.hidden = false;
            document.documentElement.classList.add('cp-cancel-modal-open');
            cancelReason.focus();
          }

          function closeCancelModal(revertSelect) {
            if (!modal) return;
            modal.hidden = true;
            document.documentElement.classList.remove('cp-cancel-modal-open');
            if (revertSelect) {
              select.value = currentStatus;
            }
          }

          select.addEventListener('change', function () {
            if (submitting) return;
            if (select.value === currentStatus) return;

            if (select.value === cancelledStatus) {
              openCancelModal();
              return;
            }

            // Unedited notes belong to the previous status. Start the new
            // status blank unless the user typed a fresh note first.
            if (noteInput && String(noteInput.value || '') === originalNote) {
              noteInput.value = '';
            }

            submitStatus();
          });

          if (confirmBtn) {
            confirmBtn.addEventListener('click', function () {
              if (!cancelReason) return;
              var reason = cancelReason.value.trim();
              if (!reason) {
                cancelReason.setCustomValidity('Please enter a reason for cancelling.');
                cancelReason.reportValidity();
                cancelReason.setCustomValidity('');
                return;
              }
              if (noteInput) {
                noteInput.value = reason;
              }
              closeCancelModal(false);
              submitStatus();
            });
          }

          document.querySelectorAll('[data-cancel-modal-dismiss]').forEach(function (el) {
            el.addEventListener('click', function () {
              closeCancelModal(true);
            });
          });

          document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal && !modal.hidden) {
              closeCancelModal(true);
            }
          });

          // Inline quick note editing (click text → edit → Enter / blur / check saves via JSON)
          var noteWrap = form.querySelector('[data-cp-show-inline-note]');
          if (noteWrap && noteInput) {
            var noteDisplay = noteWrap.querySelector('.cp-inline-note__display');
            var noteTextSpan = noteWrap.querySelector('.cp-inline-note__text');
            var noteEditor = noteWrap.querySelector('.cp-inline-note__editor');
            var noteSaveBtn = noteWrap.querySelector('[data-cp-show-note-save]');
            var noteCancelBtn = noteWrap.querySelector('[data-cp-show-note-cancel]');
            var headerStatusNote = document.getElementById('cp-header-status-note');
            var csrfMeta = document.querySelector('meta[name="csrf-token"]');
            var csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';
            var noteSaving = false;
            var noteCancelling = false;
            var noteSavingViaBtn = false;

            function notifyToast(msg, isError) {
              if (window.AdminToast && typeof window.AdminToast.show === 'function') {
                window.AdminToast.show(msg, isError ? 'error' : 'success');
              }
            }

            function renderNoteDisplay(val) {
              var clean = val ? String(val).trim() : '';
              if (noteTextSpan) {
                if (clean !== '') {
                  noteTextSpan.textContent = clean;
                  noteTextSpan.classList.remove('cp-inline-note__text--empty');
                } else {
                  noteTextSpan.textContent = 'No notes';
                  noteTextSpan.classList.add('cp-inline-note__text--empty');
                }
              }
              if (noteDisplay) {
                noteDisplay.setAttribute('title', clean || 'Click to add a quick note');
              }
              noteInput.value = clean;
              if (headerStatusNote) {
                if (clean !== '') {
                  headerStatusNote.textContent = clean.length > 80 ? clean.slice(0, 80) + '…' : clean;
                  headerStatusNote.setAttribute('title', clean);
                  headerStatusNote.hidden = false;
                } else {
                  headerStatusNote.textContent = '';
                  headerStatusNote.removeAttribute('title');
                  headerStatusNote.hidden = true;
                }
              }
            }

            function openNoteEditor() {
              if (noteSaving || submitting) return;
              noteInput.value = originalNote;
              noteDisplay.hidden = true;
              noteEditor.hidden = false;
              noteInput.focus();
              noteInput.select();
            }

            function closeNoteEditor(restore) {
              if (restore) {
                noteInput.value = originalNote;
              }
              noteEditor.hidden = true;
              noteDisplay.hidden = false;
            }

            function commitNote() {
              if (noteSaving || submitting) return;
              var nextVal = String(noteInput.value || '').trim();
              var prevVal = String(originalNote || '').trim();
              if (nextVal === prevVal) {
                closeNoteEditor(true);
                return;
              }

              noteSaving = true;
              noteInput.disabled = true;
              if (noteSaveBtn) noteSaveBtn.disabled = true;
              if (noteCancelBtn) noteCancelBtn.disabled = true;

              var url = noteWrap.getAttribute('data-status-url') || form.getAttribute('action');
              fetch(url, {
                method: 'POST',
                headers: {
                  'Content-Type': 'application/json',
                  'Accept': 'application/json',
                  'X-CSRF-TOKEN': csrfToken,
                  'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({
                  status: currentStatus,
                  note: nextVal
                })
              }).then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (data) {
                  if (!res.ok) {
                    throw new Error((data && data.message) || 'Could not save quick note.');
                  }
                  return data;
                });
              }).then(function (data) {
                var savedNote = data.status_note || '';
                originalNote = savedNote;
                renderNoteDisplay(savedNote);
                closeNoteEditor(false);
                notifyToast(data.message || (savedNote ? 'Status note saved.' : 'Status note cleared.'), false);
              }).catch(function (err) {
                notifyToast(err.message || 'Could not save quick note.', true);
                noteInput.focus();
              }).finally(function () {
                noteSaving = false;
                noteInput.disabled = false;
                if (noteSaveBtn) noteSaveBtn.disabled = false;
                if (noteCancelBtn) noteCancelBtn.disabled = false;
              });
            }

            if (noteDisplay) {
              noteDisplay.addEventListener('click', function () {
                openNoteEditor();
              });
              noteDisplay.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter' || ev.key === ' ') {
                  ev.preventDefault();
                  openNoteEditor();
                }
              });
            }

            noteInput.addEventListener('keydown', function (ev) {
              if (ev.key === 'Enter') {
                ev.preventDefault();
                commitNote();
              } else if (ev.key === 'Escape') {
                ev.preventDefault();
                noteCancelling = true;
                closeNoteEditor(true);
                if (noteDisplay) noteDisplay.focus();
                setTimeout(function () { noteCancelling = false; }, 0);
              }
            });

            noteInput.addEventListener('blur', function () {
              setTimeout(function () {
                if (noteCancelling || noteSavingViaBtn || noteSaving || noteEditor.hidden) return;
                commitNote();
              }, 120);
            });

            if (noteSaveBtn) {
              noteSaveBtn.addEventListener('mousedown', function () { noteSavingViaBtn = true; });
              noteSaveBtn.addEventListener('click', function (ev) {
                ev.preventDefault();
                noteSavingViaBtn = false;
                commitNote();
              });
            }

            if (noteCancelBtn) {
              noteCancelBtn.addEventListener('mousedown', function () { noteCancelling = true; });
              noteCancelBtn.addEventListener('click', function (ev) {
                ev.preventDefault();
                closeNoteEditor(true);
                if (noteDisplay) noteDisplay.focus();
                setTimeout(function () { noteCancelling = false; }, 0);
              });
            }
          }
        })();
      </script>
      @if (filled($project->notes))
        <script>
          (function () {
            var toggle = document.getElementById('cp-notes-toggle');
            var popover = document.getElementById('cp-notes-popover');
            if (!toggle || !popover) return;

            function closePopover() {
              toggle.setAttribute('aria-expanded', 'false');
              popover.hidden = true;
            }

            function openPopover() {
              toggle.setAttribute('aria-expanded', 'true');
              popover.hidden = false;
            }

            toggle.addEventListener('click', function (e) {
              e.preventDefault();
              if (popover.hidden) {
                openPopover();
              } else {
                closePopover();
              }
            });

            document.addEventListener('click', function (e) {
              if (popover.hidden) return;
              if (toggle.contains(e.target) || popover.contains(e.target)) return;
              closePopover();
            });

            document.addEventListener('keydown', function (e) {
              if (e.key === 'Escape') closePopover();
            });
          })();
        </script>
      @endif
    @else
      @if ($project->isCancelled())
        <p class="cp-final-note cp-final-note--cancelled">
          <i class="fa fa-times-circle"></i>
          This project is marked as <strong>Cancelled</strong>.
          @if (filled($project->cancelled_reason))
            <span class="cp-final-note-reason">Reason: {{ $project->cancelled_reason }}</span>
          @endif
        </p>
      @else
        <div class="cp-reopen-block">
          <p class="cp-final-note"><i class="fa fa-ban"></i> This project is marked as <strong>Rejected</strong>.</p>
          <form action="{{ route('admin.client-projects.reopen', $project) }}" method="post" class="cp-reopen-form" id="cp-reopen-form">
            @csrf
            <div class="cp-reopen-form-head">
              <span class="admin-label-with-tip">
                <label for="cp-reopen-status" class="cp-reopen-form-label">Reopen project</label>
                <x-admin.info-tip label="Reopen project">Restore workflow by setting a new status.</x-admin.info-tip>
              </span>
            </div>
            <div class="cp-reopen-controls">
              <select id="cp-reopen-status" name="status" class="admin-input cp-reopen-select" required>
                @foreach (\App\Models\ClientProject::reopenableStatuses() as $statusKey)
                  <option value="{{ $statusKey }}" @selected($project->suggestedReopenStatus() === $statusKey)>
                    {{ $statusLabels[$statusKey] ?? $statusKey }}
                  </option>
                @endforeach
              </select>
              <button type="submit" class="admin-btn admin-btn--primary cp-reopen-submit">
                <i class="fa fa-undo"></i> Reopen
              </button>
            </div>
            <div class="admin-form-group cp-reopen-note-wrap">
              <label for="cp-reopen-note" class="cp-reopen-note-label">Note (optional)</label>
              <input type="text" id="cp-reopen-note" name="note" class="admin-input" maxlength="2000" placeholder="e.g. Client reconsidered after follow-up call">
            </div>
          </form>
        </div>
        <script>
          (function () {
            var form = document.getElementById('cp-reopen-form');
            if (!form) return;
            form.addEventListener('submit', function (e) {
              if (!window.confirm('Reopen this rejected project and restore the selected status?')) {
                e.preventDefault();
              }
            });
          })();
        </script>
      @endif
    @endunless

    <div class="cp-header-actions">
      <a href="{{ route('admin.client-projects.edit', $project) }}" class="admin-btn admin-btn--ghost admin-btn--sm">
        <i class="fa fa-pencil"></i> Edit details
      </a>
      @if ($calendarLink)
        <a href="{{ $calendarLink }}" target="_blank" rel="noopener noreferrer" class="cp-calendar-link cp-calendar-link--btn">
          <i class="fa fa-calendar" aria-hidden="true"></i>
          <span>Add to Google Calendar</span>
        </a>
      @endif
    </div>
  </div>

  <script>
    (function () {
      var wrap = document.querySelector('[data-cp-inline-title]');
      if (!wrap) return;
      var display = wrap.querySelector('.cp-inline-title__display');
      var textSpan = wrap.querySelector('.cp-inline-title__text');
      var editor = wrap.querySelector('.cp-inline-title__editor');
      var input = wrap.querySelector('.cp-inline-title__input');
      var saveBtn = wrap.querySelector('[data-cp-title-save]');
      var cancelBtn = wrap.querySelector('[data-cp-title-cancel]');
      if (!display || !textSpan || !editor || !input) return;

      var url = wrap.getAttribute('data-name-url');
      var csrfMeta = document.querySelector('meta[name="csrf-token"]');
      var csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';
      var currentTitle = String(input.value || '').trim();
      var saving = false;
      var cancelling = false;
      var savingViaBtn = false;

      function notifyToast(msg, isError) {
        if (window.AdminToast && typeof window.AdminToast.show === 'function') {
          window.AdminToast.show(msg, isError ? 'error' : 'success');
        }
      }

      function syncTitleEverywhere(newTitle) {
        textSpan.textContent = newTitle;
        input.value = newTitle;
        var pageH1 = document.querySelector('.admin-topbar h1, header h1');
        if (pageH1) pageH1.textContent = newTitle;
        document.querySelectorAll('[data-cp-project-name-mirror]').forEach(function (el) {
          el.textContent = newTitle;
        });
        document.querySelectorAll('form input[type="hidden"][name="name"]').forEach(function (el) {
          el.value = newTitle;
        });
      }

      function openEditor() {
        if (saving) return;
        input.value = currentTitle;
        display.hidden = true;
        editor.hidden = false;
        input.focus();
        input.select();
      }

      function closeEditor(restore) {
        if (restore) {
          input.value = currentTitle;
        }
        editor.hidden = true;
        display.hidden = false;
      }

      function commitTitle() {
        if (saving) return;
        var nextTitle = String(input.value || '').trim();
        if (nextTitle === '') {
          notifyToast('Project title cannot be empty.', true);
          input.focus();
          return;
        }
        if (nextTitle === currentTitle) {
          closeEditor(true);
          return;
        }

        saving = true;
        input.disabled = true;
        if (saveBtn) saveBtn.disabled = true;
        if (cancelBtn) cancelBtn.disabled = true;

        fetch(url, {
          method: 'PATCH',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrfToken,
            'X-Requested-With': 'XMLHttpRequest'
          },
          body: JSON.stringify({ name: nextTitle })
        }).then(function (res) {
          return res.json().catch(function () { return {}; }).then(function (data) {
            if (!res.ok) {
              throw new Error((data && data.message) || 'Could not update project title.');
            }
            return data;
          });
        }).then(function (data) {
          currentTitle = (data && data.name) ? String(data.name) : nextTitle;
          syncTitleEverywhere(currentTitle);
          closeEditor(false);
          notifyToast((data && data.message) || 'Project title updated.', false);
        }).catch(function (err) {
          notifyToast(err.message || 'Could not update project title.', true);
          input.focus();
        }).finally(function () {
          saving = false;
          input.disabled = false;
          if (saveBtn) saveBtn.disabled = false;
          if (cancelBtn) cancelBtn.disabled = false;
        });
      }

      display.addEventListener('click', function () {
        openEditor();
      });
      display.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' || ev.key === ' ') {
          ev.preventDefault();
          openEditor();
        }
      });
      input.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') {
          ev.preventDefault();
          commitTitle();
        } else if (ev.key === 'Escape') {
          ev.preventDefault();
          cancelling = true;
          closeEditor(true);
          display.focus();
          setTimeout(function () { cancelling = false; }, 0);
        }
      });
      input.addEventListener('blur', function () {
        setTimeout(function () {
          if (cancelling || savingViaBtn || saving || editor.hidden) return;
          commitTitle();
        }, 120);
      });
      if (saveBtn) {
        saveBtn.addEventListener('mousedown', function () { savingViaBtn = true; });
        saveBtn.addEventListener('click', function (ev) {
          ev.preventDefault();
          savingViaBtn = false;
          commitTitle();
        });
      }
      if (cancelBtn) {
        cancelBtn.addEventListener('mousedown', function () { cancelling = true; });
        cancelBtn.addEventListener('click', function (ev) {
          ev.preventDefault();
          closeEditor(true);
          display.focus();
          setTimeout(function () { cancelling = false; }, 0);
        });
      }
    })();
  </script>

  {{-- TABS ---------------------------------------------------------------- --}}
  @php
    $quotationTabCount = $project->quotations->count();
    $contractTabCount = ($project->contract && $project->contract->hasContent()) ? 1 : 0;
    $invoiceTabCount = $project->invoices->count();
    $utilitiesTabCount = (int) ($linkedUtilities['total_count'] ?? 0);
  @endphp
  <div class="cp-tabs" role="tablist">
    <button type="button" class="cp-tab is-active" data-tab="overview" role="tab">Overview</button>
    <button type="button" class="cp-tab" data-tab="schedule" role="tab">Calendar</button>
    <button type="button" class="cp-tab" data-tab="time" role="tab">Time Tracking</button>
    <button type="button" class="cp-tab" data-tab="quotation" role="tab">
      Quotation
      @if ($quotationTabCount > 0)
        <span class="cp-tab-count">{{ $quotationTabCount }}</span>
      @endif
    </button>
    <button type="button" class="cp-tab" data-tab="contract" role="tab">
      Contract
      @if ($contractTabCount > 0)
        <span class="cp-tab-count">{{ $contractTabCount }}</span>
      @endif
    </button>
    <button type="button" class="cp-tab" data-tab="invoice" role="tab">
      Invoice
      @if ($invoiceTabCount > 0)
        <span class="cp-tab-count">{{ $invoiceTabCount }}</span>
      @endif
    </button>
    <button type="button" class="cp-tab" data-tab="financials" role="tab">Financials</button>
    <button type="button" class="cp-tab" data-tab="utilities" role="tab">
      Utilities
      @if ($utilitiesTabCount > 0)
        <span class="cp-tab-count">{{ $utilitiesTabCount }}</span>
      @endif
    </button>
    <button type="button" class="cp-tab" data-tab="history" role="tab">History</button>
  </div>

  {{-- OVERVIEW TAB --------------------------------------------------------- --}}
  <section class="cp-tab-panel is-active" data-panel="overview">
    <div class="cp-overview-grid">
      @if ($isCompleted)
        @include('admin.client_projects._final_summary', ['project' => $project])
      @endif

      @include('admin.client_projects._overview_details', ['project' => $project])

      @include('admin.client_projects._overview_quick_actions', ['project' => $project])

      @if ($linkedUtilities['has_any'] ?? false)
        <div class="admin-card cp-utilities-teaser">
          <div class="cp-utilities-teaser__text">
            <h3 class="cp-card-head">
              <span class="cp-card-head__icon" aria-hidden="true"><i class="fa fa-wrench"></i></span>
              <span>Linked utilities</span>
              <x-admin.info-tip label="Linked utilities">Saved items from admin calculators that are linked to this project.</x-admin.info-tip>
            </h3>
            <p class="cp-utilities-teaser__count">
              {{ $linkedUtilities['total_count'] }}
              {{ \Illuminate\Support\Str::plural('saved item', $linkedUtilities['total_count']) }}
            </p>
          </div>
          <a href="#utilities" class="admin-btn admin-btn--ghost admin-btn--sm">View utilities</a>
        </div>
      @endif
    </div>
  </section>

  {{-- SCHEDULE / CALENDAR TAB ---------------------------------------------- --}}
  <section class="cp-tab-panel" data-panel="schedule" id="schedule">
    @php
      $datesSet = $project->start_date && $project->end_date;
      $hasContact = $project->hasClientContactInfo();
      $canSendDates = !$isClosed && $datesSet && $hasContact;
      $lastSentDates = \App\Models\ClientCommunicationLog::query()
        ->where('client_project_id', $project->id)
        ->where('reason', \App\Models\ClientCommunicationLog::REASON_SCHEDULE_DATES_MANUAL)
        ->where('status', \App\Models\ClientCommunicationLog::STATUS_SENT)
        ->latest('sent_at')
        ->first();
      $lastSentRecipients = $lastSentDates
        ? trim($lastSentDates->recipient.($lastSentDates->cc ? ', '.$lastSentDates->cc : ''), ', ')
        : null;
      $sendDatesConfirm = $lastSentDates
        ? 'Re-send the project dates to '.($project->clientEmailRecipientsLabel() ?: 'the client').'?'
        : 'Email the project dates to '.($project->clientEmailRecipientsLabel() ?: 'the client').'?';
    @endphp

    <form id="cp-schedule-dates-form" action="{{ route('admin.client-projects.update', $project) }}" method="post" class="cp-schedule-form">
      @csrf
      @method('PUT')
      {{-- Include required fields (controller validates the full update payload). --}}
      <input type="hidden" name="name" value="{{ $project->name }}">
      <input type="hidden" name="client_name" value="{{ $project->client_name }}">
      <input type="hidden" name="client_email" value="{{ $project->client_email }}">
      <input type="hidden" name="client_phone" value="{{ $project->client_phone }}">
      <input type="hidden" name="client_address" value="{{ $project->client_address }}">
      <input type="hidden" name="notes" value="{{ $project->notes }}">

      @php
        $cpShowVisitDateVal = old('visit_date', optional($project->visit_date)?->toDateString());
        $cpShowVisitTimeVal = old('visit_time', $project->visitTimeForInput());
        $cpShowVisitExpandOpen = (bool) old('visit_required', $project->visit_required)
          || (bool) old('visit_done', $project->visit_done)
          || filled($cpShowVisitDateVal)
          || $errors->has('visit_date')
          || $errors->has('visit_time');
      @endphp
      <div class="cp-schedule-grid">
        <div class="admin-card cp-visit-card cp-visit-section">
          @include('admin.client_projects._visit_required_toggle', [
            'visitRequiredId' => 'cp-visit-required',
            'visitRequiredChecked' => old('visit_required', $project->visit_required),
            'expandableId' => 'cp-schedule-visit-expandable',
            'visitDateId' => 'cp-visit-date',
            'visitDateValue' => $cpShowVisitDateVal,
            'visitTimeId' => 'cp-visit-time',
            'visitTimeValue' => $cpShowVisitTimeVal,
            'expandOpen' => $cpShowVisitExpandOpen,
            'showVisitDone' => true,
            'visitDoneId' => 'cp-visit-done',
            'visitDoneChecked' => old('visit_done', $project->visit_done),
          ])
        </div>

        <div class="admin-card cp-schedule-dates-card">
          <h3 class="cp-card-head cp-schedule-card-heading">
            <span class="cp-card-head__icon" aria-hidden="true"><i class="fa fa-calendar"></i></span>
            <span class="admin-heading-copy">Start &amp; End dates
              <x-admin.info-tip label="Start and End dates">Saving both dates schedules the project on the Project Calendar and emails you a Google Calendar link. Picking dates on the calendar saves them immediately.</x-admin.info-tip>
            </span>
          </h3>
        <div id="cp-schedule-date-warning" class="admin-flash admin-flash--warning admin-flash--js-hidden" role="alert"></div>

        @include('admin.partials.schedule_date_picker', [
          'startDateId' => 'cp-start',
          'endDateId' => 'cp-end',
          'excludeProjectId' => $project->id,
          'saveUrl' => route('admin.client-projects.schedule-dates.update', $project),
          'hint' => 'See other projects\' booked days, click two days (start, then end), then Use these dates to save.',
        ])

        <div class="admin-form-grid-2 cp-schedule-dates">
          <div class="admin-form-group">
            <label for="cp-start" class="cp-schedule-date-label">Start date</label>
            <input class="admin-input" type="date" id="cp-start" name="start_date" value="{{ old('start_date', optional($project->start_date)->toDateString()) }}">
            @error('start_date') <p class="admin-form-error">{{ $message }}</p> @enderror
          </div>
          <div class="admin-form-group">
            @include('admin.partials.tipped_label', [
              'label' => 'End date',
              'for' => 'cp-end',
              'tipText' => 'Same-day start & end is allowed.',
              'tipLabel' => 'End date',
            ])
            <input class="admin-input" type="date" id="cp-end" name="end_date" value="{{ old('end_date', optional($project->end_date)->toDateString()) }}">
            @error('end_date') <p class="admin-form-error">{{ $message }}</p> @enderror
          </div>
        </div>

        @if ($project->start_date && $project->end_date)
          <div class="cp-schedule-summary cp-schedule-summary--with-action">
            <span class="cp-schedule-summary__dates">
              <strong>Scheduled:</strong>
              {{ \App\Models\ClientProject::formatDate($project->start_date) }}
              <span class="cp-schedule-summary__arrow" aria-hidden="true">→</span>
              {{ \App\Models\ClientProject::formatDate($project->end_date) }}
            </span>
            @if ($calendarLink)
              <a href="{{ $calendarLink }}" target="_blank" rel="noopener noreferrer" class="cp-calendar-link">
                <i class="fa fa-calendar" aria-hidden="true"></i>
                <span>Add to Google Calendar</span>
              </a>
            @endif
          </div>
        @endif

        @unless ($isClosed)
          @if (!$datesSet)
            <p class="admin-form-help cp-send-dates-note cp-send-dates-note--warn">
              <i class="fa fa-exclamation-triangle"></i>
              Save both dates first to enable <strong>Send dates to client</strong>.
            </p>
          @elseif (!$hasContact)
            <p class="admin-form-help cp-send-dates-note cp-send-dates-note--warn">
              <i class="fa fa-exclamation-triangle"></i>
              Missing client contact info: {{ implode(', ', $project->missingClientContactFields()) }}.
              <a href="{{ route('admin.client-projects.edit', $project) }}">Edit project details</a> to fix.
            </p>
          @endif

          @if ($lastSentDates)
            <p class="admin-form-help cp-send-dates-note">
              <i class="fa fa-check-circle cp-icon--success" aria-hidden="true"></i>
              Dates last emailed on
              <strong>{{ \App\Models\ClientProject::formatDateTime($lastSentDates->sent_at) }}</strong>
              to {{ $lastSentRecipients ?: $project->clientEmailRecipientsLabel() }}.
            </p>
          @endif
        @endunless

        <div class="cp-schedule-actions">
          <button type="submit" class="admin-btn admin-btn--primary">Save dates</button>
          @unless ($isClosed)
            {{-- This button lives in the dates card but submits the small
                 #cp-send-dates-form below via the HTML5 `form=` attribute. --}}
            <button type="submit"
                    form="cp-send-dates-form"
                    class="admin-btn admin-btn--primary cp-send-dates-btn"
                    @disabled(!$canSendDates)
                    title="Email {{ $project->clientEmailRecipientsLabel() ?: 'the client' }} the scheduled dates.">
              <i class="fa fa-paper-plane"></i>
              {{ $lastSentDates ? 'Re-send dates to client' : 'Send dates to client' }}
            </button>
          @endunless
        </div>
        </div>
      </div>
    </form>

    {{-- Standalone form for the "Send dates to client" button placed inside
         the dates card above (referenced via `form="cp-send-dates-form"`).
         Kept separate so its POST doesn't piggyback on the project-update
         payload. --}}
    @unless ($isClosed)
      <form id="cp-send-dates-form"
            action="{{ route('admin.client-projects.schedule-dates.send', $project) }}"
            method="post"
            class="cp-send-dates-form"
            onsubmit="return confirm('{{ $sendDatesConfirm }}');">
        @csrf
      </form>
    @endunless

    {{-- Hourly-only: manual "service confirmation" email. The rate was
         agreed verbally up front, so the client doesn't get the automatic
         pre-quote acknowledgement — instead Jonas sends this confirmation once
         the dates are locked in. --}}
    @if ($project->billing_type === \App\Models\ClientProject::BILLING_HOURLY && !$isClosed)
      <div class="admin-card cp-service-confirmation-card">
        <h3 class="cp-form-help-flush">
          Service confirmation
          <x-admin.info-tip label="Service confirmation">
            Hourly-billing projects skip the quotation flow because the rate was agreed verbally.
            Once the dates are saved above, send the client a confirmation email with the scheduled
            {{ $project->start_date && $project->end_date && \Illuminate\Support\Carbon::parse($project->start_date)->isSameDay(\Illuminate\Support\Carbon::parse($project->end_date)) ? 'date' : 'dates' }},
            hourly rate, materials policy, and payment instructions.
          </x-admin.info-tip>
        </h3>

        @php
          $datesSet = $project->start_date && $project->end_date;
          $hasContact = $project->hasClientContactInfo();
          $alreadySent = (bool) $project->service_confirmation_sent_at;
          $canSend = $datesSet && $hasContact;
        @endphp

        @if (!$datesSet)
          <p class="admin-form-help cp-send-dates-note cp-send-dates-note--warn">
            <i class="fa fa-exclamation-triangle"></i>
            Save both the start and end dates before you can send the confirmation.
          </p>
        @elseif (!$hasContact)
          <p class="admin-form-help cp-send-dates-note cp-send-dates-note--warn">
            <i class="fa fa-exclamation-triangle"></i>
            Missing client contact info: {{ implode(', ', $project->missingClientContactFields()) }}.
            <a href="{{ route('admin.client-projects.edit', $project) }}">Edit project details</a> to fix.
          </p>
        @endif

        @if ($alreadySent)
          <p class="admin-form-help">
            <i class="fa fa-check-circle cp-icon--success" aria-hidden="true"></i>
            Last sent on
            <strong>{{ \App\Models\ClientProject::formatDateTime($project->service_confirmation_sent_at) }}</strong>.
          </p>
        @endif

        <form action="{{ route('admin.client-projects.service-confirmation.send', $project) }}"
              method="post"
              class="cp-schedule-form"
              onsubmit="return confirm('{{ $alreadySent ? 'Re-send the service confirmation email to '.($project->clientEmailRecipientsLabel() ?: 'the client').'?' : 'Send the service confirmation email to '.($project->clientEmailRecipientsLabel() ?: 'the client').'?' }}');">
          @csrf
          <button type="submit"
                  class="admin-btn admin-btn--primary"
                  @disabled(!$canSend)>
            <i class="fa fa-paper-plane"></i>
            {{ $alreadySent ? 'Re-send service confirmation' : 'Send service confirmation' }}
          </button>
        </form>
      </div>
    @endif

  </section>

  {{-- TIME TRACKING TAB --------------------------------------------------- --}}
  <section class="cp-tab-panel" data-panel="time" id="time">
    @if (!$isAccepted)
      <div class="admin-card cp-locked">
        <h3>Time tracking is locked</h3>
        <p>Time entries become available once the project status is <strong>Proposal Accepted</strong> or later.</p>
      </div>
    @else
      @include('admin.client_projects._time', ['project' => $project])
      @include('admin.client_projects._helper_time', ['project' => $project, 'activeHelpers' => $activeHelpers ?? collect()])
    @endif
  </section>

  {{-- QUOTATION TAB ------------------------------------------------------- --}}
  <section class="cp-tab-panel" data-panel="quotation" id="quotation">
    @include('admin.client_projects._quotation', ['project' => $project])
  </section>

  {{-- CONTRACT TAB -------------------------------------------------------- --}}
  <section class="cp-tab-panel" data-panel="contract" id="contract">
    @include('admin.client_projects._contract', ['project' => $project])
  </section>

  {{-- INVOICE TAB --------------------------------------------------------- --}}
  <section class="cp-tab-panel" data-panel="invoice" id="invoice">
    @include('admin.client_projects._invoice', ['project' => $project])
  </section>

  {{-- FINANCIALS TAB ------------------------------------------------------- --}}
  <section class="cp-tab-panel" data-panel="financials" id="financials">
    @if (!$isAccepted)
      <div class="admin-card cp-locked">
        <h3>Financials are locked</h3>
        <p>Financial details become available once the project status is <strong>Proposal Accepted</strong> or later.</p>
      </div>
    @else
      @include('admin.client_projects._financials', ['project' => $project])
    @endif
  </section>

  {{-- UTILITIES TAB ------------------------------------------------------- --}}
  <section class="cp-tab-panel" data-panel="utilities" id="utilities">
    @include('admin.client_projects._utilities', ['project' => $project, 'linkedUtilities' => $linkedUtilities])
  </section>

  {{-- HISTORY TAB --------------------------------------------------------- --}}
  <section class="cp-tab-panel" data-panel="history" id="history">
    <div class="admin-card">
      <h3 class="cp-card-head">
        <span class="cp-card-head__icon" aria-hidden="true"><i class="fa fa-history"></i></span>
        <span>Status history</span>
        <x-admin.info-tip label="Status history">
          Chronological log of status transitions and key project events.
        </x-admin.info-tip>
      </h3>
      @if ($project->statusHistory->isEmpty())
        <div class="cp-history-empty">
          <div class="cp-empty-state-icon" aria-hidden="true"><i class="fa fa-history"></i></div>
          <h4 class="cp-empty-state-title">No history yet</h4>
        </div>
      @else
        <div class="admin-table-scroll cp-history-scroll">
        <table class="admin-table cp-history-table">
          <thead>
            <tr>
              <th>When</th>
              <th>Event</th>
              <th>Note</th>
              <th>By</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($project->statusHistory as $entry)
              <tr>
                <td data-label="When" class="cp-history-when">{{ $entry->changedAtDisplay() }}</td>
                <td data-label="Event" class="cp-history-event">
                  @if ($entry->isEvent())
                    <span class="cp-badge cp-history-badge" style="background:#e5e7eb;color:#4b5563;">Event</span>
                  @else
                    <span class="cp-badge cp-history-badge" style="background:#dbeafe;color:#1e40af;">
                      {{ $entry->fromLabel() }} → {{ $entry->toLabel() }}
                    </span>
                  @endif
                </td>
                <td data-label="Note" class="cp-history-note">{{ $entry->note ?: '—' }}</td>
                <td data-label="By" class="cp-history-by">{{ $entry->user?->email ?? 'system' }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
        </div>
      @endif
    </div>
  </section>

  {{-- TAB SCRIPT ---------------------------------------------------------- --}}
  <script>
    (function () {
      var tabs = document.querySelectorAll('.cp-tab');
      var panels = document.querySelectorAll('.cp-tab-panel');
      if (!tabs.length) return;

      function show(key) {
        tabs.forEach(function (t) {
          t.classList.toggle('is-active', t.getAttribute('data-tab') === key);
        });
        panels.forEach(function (p) {
          p.classList.toggle('is-active', p.getAttribute('data-panel') === key);
        });
        // remember last tab for a refresh within the same page session
        try { sessionStorage.setItem('cpActiveTab-{{ $project->id }}', key); } catch (e) {}
      }

      tabs.forEach(function (t) {
        t.addEventListener('click', function () { show(t.getAttribute('data-tab')); });
      });

      // Priority: explicit URL hash (e.g. /show#contract) wins over the
      // session-remembered tab. This lets the controller redirect a user
      // back to the right tab after a save/email action.
      var hashTab = (window.location.hash || '').replace('#', '');
      if (hashTab && document.querySelector('.cp-tab[data-tab="' + hashTab + '"]')) {
        show(hashTab);
      } else {
        try {
          var saved = sessionStorage.getItem('cpActiveTab-{{ $project->id }}');
          if (saved) show(saved);
        } catch (e) {}
      }

      window.addEventListener('hashchange', function () {
        var tab = (window.location.hash || '').replace('#', '');
        if (tab && document.querySelector('.cp-tab[data-tab="' + tab + '"]')) {
          show(tab);
        }
      });

      document.addEventListener('click', function (e) {
        var link = e.target.closest('[data-cp-jump-tab]');
        if (!link) return;
        var key = link.getAttribute('data-cp-jump-tab');
        if (key && document.querySelector('.cp-tab[data-tab="' + key + '"]')) {
          e.preventDefault();
          show(key);
          var tabsBar = document.querySelector('.cp-tabs');
          if (tabsBar) {
            tabsBar.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
          }
        }
      });
    })();
  </script>
  <script>
    (function () {
      var form = document.getElementById('cp-schedule-dates-form');
      if (!form) return;
      var start = form.querySelector('[name="start_date"]');
      var end = form.querySelector('[name="end_date"]');
      var warn = document.getElementById('cp-schedule-date-warning');
      var visitCb = document.getElementById('cp-visit-required');
      var visitDate = document.getElementById('cp-visit-date');
      var visitTime = document.getElementById('cp-visit-time');
      var visitDoneCb = document.getElementById('cp-visit-done');
      var visitExpand = document.getElementById('cp-schedule-visit-expandable');

      function syncVisitExpandable() {
        if (!visitExpand) return;
        var required = visitCb ? visitCb.checked : false;
        var done = visitDoneCb ? visitDoneCb.checked : false;
        var open = required || done;
        visitExpand.classList.toggle('is-open', open);
        visitExpand.setAttribute('aria-hidden', open ? 'false' : 'true');
      }

      function syncVisitFields() {
        if (!visitDate) return;
        var required = visitCb ? visitCb.checked : false;
        var done = visitDoneCb ? visitDoneCb.checked : false;
        if (!required && !done) {
          visitDate.value = '';
          if (visitTime) visitTime.value = '';
        }
        visitDate.readOnly = !!done;
        visitDate.disabled = !done && !required;
        visitDate.classList.toggle('cp-visit-date-input--locked', !!done || !required);
        if (visitTime) {
          visitTime.readOnly = !!done;
          visitTime.disabled = !done && !required;
          visitTime.classList.toggle('cp-visit-time-input--locked', !!done || !required);
        }
        syncVisitExpandable();
      }

      function checkScheduleDates() {
        if (!start || !end || !warn) return true;
        if (!start.value || !end.value) {
          warn.classList.add('admin-flash--js-hidden');
          warn.textContent = '';
          return true;
        }
        if (start.value> end.value) {
          warn.textContent = 'The start date is after the end date. Choose an end date on or after the start date (same day is fine), then save.';
          warn.classList.remove('admin-flash--js-hidden');
          return false;
        }
        warn.classList.add('admin-flash--js-hidden');
        warn.textContent = '';
        return true;
      }

      if (start && end && warn) {
        start.addEventListener('change', checkScheduleDates);
        end.addEventListener('change', checkScheduleDates);
      }
      if (visitCb) visitCb.addEventListener('change', syncVisitFields);
      if (visitDoneCb) visitDoneCb.addEventListener('change', syncVisitFields);
      if (visitDate) visitDate.addEventListener('change', syncVisitExpandable);
      if (visitDate) visitDate.addEventListener('input', syncVisitExpandable);
      syncVisitFields();

      form.addEventListener('submit', function (e) {
        if (visitDate && visitCb && !visitCb.checked && !(visitDoneCb && visitDoneCb.checked)) {
          visitDate.disabled = false;
          visitDate.readOnly = false;
          visitDate.value = '';
          if (visitTime) {
            visitTime.disabled = false;
            visitTime.readOnly = false;
            visitTime.value = '';
          }
        }
        if (!checkScheduleDates()) {
          e.preventDefault();
          if (warn) warn.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
      });
    })();
  </script>
  <script src="{{ asset('js/admin-vehicles.js') }}?v={{ @filemtime(public_path('js/admin-vehicles.js')) ?: time() }}" defer></script>
@endsection
