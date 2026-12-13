@php
  $visitDateVal = old('visit_date', optional($project->visit_date)?->toDateString());
  $visitTimeVal = old('visit_time', $project->visitTimeForInput());
  $startDateVal = old('start_date', optional($project->start_date)->toDateString());
  $endDateVal = old('end_date', optional($project->end_date)->toDateString());
  $visitFormOpen = $errors->has('visit_date') || $errors->has('visit_time');
  $scheduleFormOpen = $errors->has('start_date') || $errors->has('end_date');
  $visitRequiredInitial = old('visit_required', $project->visit_required) ? '1' : '0';

  if ($project->visit_done) {
    $visitDisplay = 'Done';
    if ($project->visit_date) {
      $visitDisplay .= ' ('.$project->visitDateTimeDisplay().')';
    }
  } elseif ($project->visit_date) {
    $visitDisplay = $project->visitDateTimeDisplay();
  } elseif ($project->visit_required) {
    $visitDisplay = 'Required, date not set yet';
  } else {
    $visitDisplay = 'Not set';
  }

  if ($project->start_date && $project->end_date) {
    $scheduleDisplay = \App\Models\ClientProject::formatDate($project->start_date)
      .' to '
      .\App\Models\ClientProject::formatDate($project->end_date);
  } elseif ($project->start_date) {
    $scheduleDisplay = \App\Models\ClientProject::formatDate($project->start_date);
  } elseif ($project->end_date) {
    $scheduleDisplay = \App\Models\ClientProject::formatDate($project->end_date);
  } else {
    $scheduleDisplay = 'Not set';
  }

  $secondaryEmail = $project->secondaryClientEmail();
  $billingEmail = $project->billingClientEmail();
  $formattedPhone = \App\Models\ClientProject::formatPhone($project->client_phone);

  // Travel row uses the exact same data source and calculation as Estimated travel cost.
  $overviewTravelCost = null;
  $overviewTravelMeta = null;
  try {
    $travelMaps = app(\App\Services\GoogleMapsService::class);
    $project->copyServiceCoordinatesFromDirectory();
    if (
      $travelMaps->isConfigured()
      && $travelMaps->isDistanceMatrixConfigured()
      && $project->hasServiceCoordinates()
    ) {
      $travelSettings = \App\Models\CompanySetting::current();
      $travelVehicle = \App\Models\Vehicle::active();
      if (
        $travelSettings->hasHomeCoordinates()
        && $travelVehicle
        && $travelVehicle->hasFuelConsumption()
        && $travelSettings->hasGasPrice()
      ) {
        $travelResp = app(\App\Http\Controllers\Admin\ClientProjectTravelController::class)
          ->estimate($project, $travelMaps)
          ->getData(true);
        if (!empty($travelResp['ok']) && !empty($travelResp['fuel_cost_formatted'])) {
          $overviewTravelCost = $travelResp['fuel_cost_formatted'];
          $metaParts = [];
          if (isset($travelResp['round_trip_km']) && $travelResp['round_trip_km'] !== '') {
            $metaParts[] = $travelResp['round_trip_km'].' km';
          }
          if (!empty($travelResp['duration_text'])) {
            $cleanDur = preg_replace(['/^~/', '/\s+round trip$/i'], ['about ', ''], (string) $travelResp['duration_text']);
            $cleanDur = trim((string) $cleanDur);
            if ($cleanDur !== '') {
              $metaParts[] = $cleanDur;
            }
          }
          if (!empty($metaParts)) {
            $overviewTravelMeta = implode(', ', $metaParts);
          }
        }
      }
    }
  } catch (\Throwable $e) {
    $overviewTravelCost = null;
    $overviewTravelMeta = null;
  }
@endphp

<div class="admin-card cp-overview-details-card">
  <h3 class="cp-card-head">
    <span class="cp-card-head__icon" aria-hidden="true"><i class="fa fa-info-circle"></i></span>
    <span>Details</span>
  </h3>
  <dl class="cp-dl">
    @if (filled(trim((string) $project->name)))
      <dt>Project name</dt><dd data-cp-project-name-mirror>{{ $project->name }}</dd>
    @endif

    @if (filled(trim((string) $project->client_name)))
      <dt>Client</dt><dd>@include('admin.partials.client_directory_link', [
        'project' => $project,
        'label' => $project->client_name,
      ])</dd>
    @endif

    @if (filled(trim((string) $project->client_contact_name)))
      <dt>Contact person</dt><dd>{{ $project->client_contact_name }}</dd>
    @endif

    @if (filled(trim((string) $project->client_email)))
      <dt>Email</dt><dd>@include('admin.partials.client_directory_link', [
        'project' => $project,
        'label' => $project->client_email,
        'fallbackMailto' => true,
      ])</dd>
    @endif

    @if (filled($secondaryEmail))
      <dt>Secondary email</dt><dd>{{ $secondaryEmail }}</dd>
    @endif

    @if (filled($billingEmail))
      <dt>Billing email</dt><dd><a href="mailto:{{ $billingEmail }}" class="admin-client-link">{{ $billingEmail }}</a></dd>
    @endif

    <dt>Phone</dt><dd>{{ $formattedPhone ?: 'Not set' }}</dd>

    @if (filled(trim((string) $project->client_address)))
      <dt>Address</dt><dd>{{ $project->client_address }}</dd>
    @endif

    <dt>
      <span class="cp-overview-dt">
        Visit
        <x-admin.info-tip label="Visit">On site visit before quoting. Set a date when you know it.</x-admin.info-tip>
      </span>
    </dt>
    <dd class="cp-overview-editable" data-cp-overview-editable="visit">
      <div class="cp-overview-value-row">
        <span class="cp-overview-value" data-cp-overview-visit-value>{{ $visitDisplay }}</span>
        <button type="button"
                class="cp-overview-edit-btn"
                data-cp-overview-edit="visit"
                aria-expanded="{{ $visitFormOpen ? 'true' : 'false' }}"
                aria-controls="cp-overview-visit-form"
                aria-label="Edit visit">
          <i class="fa fa-pencil" aria-hidden="true"></i>
        </button>
      </div>
      <form id="cp-overview-visit-form"
            class="cp-overview-inline-form"
            action="{{ route('admin.client-projects.update', $project) }}"
            method="post"
            data-cp-overview-form="visit"
            @unless ($visitFormOpen) hidden @endunless>
        @csrf
        @method('PUT')
        <input type="hidden" name="name" value="{{ $project->name }}">
        <input type="hidden" name="client_name" value="{{ $project->client_name }}">
        <input type="hidden" name="return_tab" value="overview">
        <input type="hidden"
               name="visit_required"
               value="{{ $visitRequiredInitial }}"
               data-cp-overview-visit-required>
        <div class="cp-overview-inline-fields">
          <div class="admin-form-group">
            <label for="cp-overview-visit-date">Visit date</label>
            <input class="admin-input"
                   type="date"
                   id="cp-overview-visit-date"
                   name="visit_date"
                   value="{{ $visitDateVal }}"
                   data-cp-overview-visit-date>
            @error('visit_date') <p class="admin-form-error">{{ $message }}</p> @enderror
          </div>
          <div class="admin-form-group">
            <label for="cp-overview-visit-time">Time</label>
            <input class="admin-input"
                   type="time"
                   id="cp-overview-visit-time"
                   name="visit_time"
                   value="{{ $visitTimeVal }}"
                   step="900"
                   data-cp-overview-visit-time>
            @error('visit_time') <p class="admin-form-error">{{ $message }}</p> @enderror
          </div>
        </div>
        <div class="cp-overview-inline-actions">
          <button type="submit" class="admin-btn admin-btn--primary admin-btn--sm">Save visit</button>
          <button type="button" class="admin-btn admin-btn--ghost admin-btn--sm" data-cp-overview-cancel="visit">Cancel</button>
        </div>
      </form>
    </dd>

    <dt>
      <span class="cp-overview-dt">
        Schedule
        <x-admin.info-tip label="Schedule">Project start and end as shown on the Project Calendar and used for the Google Calendar email.</x-admin.info-tip>
      </span>
    </dt>
    <dd class="cp-overview-editable" data-cp-overview-editable="schedule">
      <div class="cp-overview-value-row">
        <span class="cp-overview-value" data-cp-overview-schedule-value>{{ $scheduleDisplay }}</span>
        <button type="button"
                class="cp-overview-edit-btn"
                data-cp-overview-edit="schedule"
                aria-expanded="{{ $scheduleFormOpen ? 'true' : 'false' }}"
                aria-controls="cp-overview-schedule-form"
                aria-label="Edit schedule">
          <i class="fa fa-pencil" aria-hidden="true"></i>
        </button>
      </div>
      <form id="cp-overview-schedule-form"
            class="cp-overview-inline-form"
            action="{{ route('admin.client-projects.update', $project) }}"
            method="post"
            data-cp-overview-form="schedule"
            @unless ($scheduleFormOpen) hidden @endunless>
        @csrf
        @method('PUT')
        <input type="hidden" name="name" value="{{ $project->name }}">
        <input type="hidden" name="client_name" value="{{ $project->client_name }}">
        <input type="hidden" name="return_tab" value="overview">
        <div class="cp-overview-inline-fields">
          <div class="admin-form-group">
            <label for="cp-overview-start-date">Start date</label>
            <input class="admin-input"
                   type="date"
                   id="cp-overview-start-date"
                   name="start_date"
                   value="{{ $startDateVal }}">
            @error('start_date') <p class="admin-form-error">{{ $message }}</p> @enderror
          </div>
          <div class="admin-form-group">
            <label for="cp-overview-end-date">End date</label>
            <input class="admin-input"
                   type="date"
                   id="cp-overview-end-date"
                   name="end_date"
                   value="{{ $endDateVal }}">
            @error('end_date') <p class="admin-form-error">{{ $message }}</p> @enderror
          </div>
        </div>
        <div class="cp-overview-inline-actions">
          <button type="submit" class="admin-btn admin-btn--primary admin-btn--sm">Save schedule</button>
          <button type="button" class="admin-btn admin-btn--ghost admin-btn--sm" data-cp-overview-cancel="schedule">Cancel</button>
        </div>
      </form>
    </dd>

    <dt>
      <span class="cp-overview-dt">
        Travel
        <x-admin.info-tip label="Travel">Round trip fuel cost, distance, and drive time using your home / office address and active vehicle. Refresh or edit vehicle settings on More details.</x-admin.info-tip>
      </span>
    </dt>
    <dd class="cp-overview-travel"
        data-cp-overview-travel
        data-url="{{ route('admin.client-projects.travel-estimate', $project) }}">
      @if ($overviewTravelCost)
        <span class="cp-overview-travel__cost" data-cp-overview-travel-cost>{{ $overviewTravelCost }}</span>
        <span class="cp-overview-travel__meta" data-cp-overview-travel-meta @if(!$overviewTravelMeta) hidden @endif>{{ $overviewTravelMeta ? '('.$overviewTravelMeta.')' : '' }}</span>
      @else
        <span class="cp-overview-travel__cost" data-cp-overview-travel-cost>Not set</span>
        <span class="cp-overview-travel__meta" data-cp-overview-travel-meta hidden></span>
      @endif
    </dd>
  </dl>

  @if ($project->notes)
    <h3 class="cp-overview-notes-heading">Notes</h3>
    <div class="cp-notes-box">{{ $project->notes }}</div>
  @endif

  <div class="cp-overview-details-card__foot">
    <a href="{{ route('admin.client-projects.edit', $project) }}"
       class="admin-btn admin-btn--ghost admin-btn--sm cp-overview-more-details"
       data-cp-overview-more-details>
      <span>More details</span>
      <i class="fa fa-arrow-right" aria-hidden="true"></i>
    </a>
  </div>
</div>