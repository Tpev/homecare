<?php

namespace App\Livewire\Admin;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use App\Services\FamilyAcquisition\FamilyFollowUpCallService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Layout('layouts.app')]
class LeadsIndex extends Component
{
    use WithPagination;

    private const BOARD_STAGE_INITIAL_LIMIT = 8;

    private const BOARD_STAGE_LOAD_MORE_COUNT = 8;

    public string $q = '';

    public string $assessmentSearch = '';

    public bool $assessmentFollowUpsOnly = false;

    public string $pipeline = Lead::TYPE_FAMILY;

    public string $status = 'all';

    public string $assigned = 'all';

    public string $source = 'all';

    public string $priority = 'all';

    public string $sort = 'next_follow_up_at';

    public string $dir = 'asc';

    public int $perPage = 25;

    /** @var array<string, int> */
    public array $boardStageLimits = [];

    public bool $showCreateForm = false;

    public ?int $selectedLeadId = null;

    /** @var array<string, mixed> */
    public array $leadForm = [];

    /** @var array<string, mixed> */
    public array $activityForm = [];

    protected $queryString = [
        'q' => ['except' => ''],
        'pipeline' => ['except' => Lead::TYPE_FAMILY],
        'status' => ['except' => 'all'],
        'assigned' => ['except' => 'all'],
        'source' => ['except' => 'all'],
        'priority' => ['except' => 'all'],
        'sort' => ['except' => 'next_follow_up_at'],
        'dir' => ['except' => 'asc'],
        'perPage' => ['except' => 25],
        'selectedLeadId' => ['as' => 'lead', 'except' => null],
    ];

    public function mount(): void
    {
        if ($this->pipeline === 'caregivers') {
            abort_unless(auth()->user()?->canAccessCaregiverCrm(), 403);
        } elseif (! isset($this->pipelineOptions()[$this->pipeline])) {
            $this->pipeline = Lead::TYPE_FAMILY;
        }

        $this->resetLeadForm();
        $this->resetActivityForm();
        if ($this->selectedLeadId && $this->selectedLead) {
            $this->loadLeadForm($this->selectedLead);
        }
    }

    #[On('lead-sms-updated')]
    public function refreshSmsTimeline(): void
    {
        unset($this->selectedLead);
    }

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->canAccessCrm() && $user->fresh()?->canAccessCrm(), 403);
    }

    public function updatingQ(): void
    {
        $this->resetPage();
        $this->resetBoardStageLimits();
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function updatingAssessmentSearch(): void
    {
        $this->resetPage();
    }

    public function updatingAssessmentFollowUpsOnly(): void
    {
        $this->resetPage();
    }

    public function updatingAssigned(): void
    {
        $this->resetPage();
        $this->resetBoardStageLimits();
    }

    public function updatingSource(): void
    {
        $this->resetPage();
        $this->resetBoardStageLimits();
    }

    public function updatingPriority(): void
    {
        $this->resetPage();
        $this->resetBoardStageLimits();
    }

    public function updatingPerPage(): void
    {
        $this->resetPage();
    }

    public function setPipeline(string $pipeline): void
    {
        if ($pipeline === 'caregivers') {
            abort_unless(auth()->user()?->canAccessCaregiverCrm(), 403);
        } elseif (! isset($this->pipelineOptions()[$pipeline])) {
            return;
        }

        $this->pipeline = $pipeline;
        $this->reset('assessmentSearch', 'assessmentFollowUpsOnly');
        $this->status = 'all';
        $this->selectedLeadId = null;
        $this->showCreateForm = false;
        $this->resetValidation();
        $this->resetBoardStageLimits();
        $this->resetLeadForm();
        $this->resetPage();
    }

    public function loadMoreBoardStage(string $stage): void
    {
        if (! array_key_exists($stage, $this->currentStageOptions())) {
            return;
        }

        $currentLimit = max(
            self::BOARD_STAGE_INITIAL_LIMIT,
            (int) ($this->boardStageLimits[$stage] ?? self::BOARD_STAGE_INITIAL_LIMIT)
        );

        $this->boardStageLimits[$stage] = $currentLimit + self::BOARD_STAGE_LOAD_MORE_COUNT;
    }

    public function exportStage(string $stage): StreamedResponse
    {
        $this->assertLeadPipeline();
        $stageOptions = $this->currentStageOptions();

        abort_unless(array_key_exists($stage, $stageOptions), 404);

        $pipelineLabel = $this->pipeline === Lead::TYPE_REFERRAL ? 'referral-sources' : 'family-leads';
        $filename = implode('-', [
            $pipelineLabel,
            Str::slug($stageOptions[$stage]),
            now()->format('Y-m-d-His'),
        ]).'.csv';

        return response()->streamDownload(function () use ($stage): void {
            $stream = fopen('php://output', 'wb');

            if ($stream === false) {
                return;
            }

            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, [
                'Lead ID',
                'Pipeline',
                'Stage',
                'Priority',
                'Contact name',
                'Role / relationship',
                'Organization',
                'Email',
                'Phone',
                'Location',
                'ZIP',
                'Owner',
                'Source',
                'Source detail',
                'Submitted at',
                'First call at',
                'First connected at',
                'Last contacted at',
                'Next follow-up at',
                'Converted at',
                'Do not contact at',
                'Call attempts',
                'Unanswered attempts',
                'Closed reason',
                'Created at',
                'Updated at',
                'Activity history and comments',
                'Additional lead data',
            ]);

            $this->baseQuery(applyStatus: false)
                ->where('status', $stage)
                ->with([
                    'assignedAdmin:id,name,email',
                    'activities.actor:id,name,email',
                ])
                ->orderBy('id')
                ->chunkById(200, function ($leads) use ($stream): void {
                    foreach ($leads as $lead) {
                        fputcsv($stream, array_map($this->csvCell(...), [
                            $lead->id,
                            $lead->pipelineLabel(),
                            $lead->stageLabel(),
                            ucfirst((string) ($lead->priority ?: Lead::PRIORITY_NORMAL)),
                            $lead->name,
                            $lead->contact_role,
                            $lead->company,
                            $lead->email,
                            $lead->phone,
                            $lead->location,
                            $lead->zip,
                            $lead->assignedAdmin?->name ?: 'Unassigned',
                            $lead->sourceLabel(),
                            $lead->source_detail,
                            $this->exportDate($lead->submitted_at),
                            $this->exportDate($lead->first_call_at),
                            $this->exportDate($lead->first_connected_at),
                            $this->exportDate($lead->last_contacted_at),
                            $this->exportDate($lead->next_follow_up_at),
                            $this->exportDate($lead->converted_at),
                            $this->exportDate($lead->do_not_contact_at),
                            $lead->call_attempt_count,
                            $lead->unanswered_attempt_count,
                            $lead->closed_reason,
                            $this->exportDate($lead->created_at),
                            $this->exportDate($lead->updated_at),
                            $this->exportActivityHistory($lead),
                            $lead->data ? json_encode($lead->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '',
                        ]));
                    }
                });

            fclose($stream);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function setSort(string $field): void
    {
        $allowed = ['created_at', 'updated_at', 'status', 'name', 'company', 'source', 'priority', 'last_contacted_at', 'next_follow_up_at'];

        if (! in_array($field, $allowed, true)) {
            return;
        }

        if ($this->sort === $field) {
            $this->dir = $this->dir === 'asc' ? 'desc' : 'asc';

            return;
        }

        $this->sort = $field;
        $this->dir = in_array($field, ['created_at', 'updated_at', 'last_contacted_at'], true) ? 'desc' : 'asc';
    }

    public function toggleCreateForm(): void
    {
        $this->assertLeadPipeline();
        $this->showCreateForm = ! $this->showCreateForm;
        $this->resetValidation();

        if ($this->showCreateForm) {
            $this->resetLeadForm();
        }
    }

    public function createLead(): void
    {
        $this->assertLeadPipeline();
        $data = $this->validateLeadForm();
        $notes = trim((string) ($data['notes'] ?? ''));
        unset($data['notes']);

        $lead = Lead::query()->create(array_merge($data, [
            'lead_type' => $this->pipeline,
            'status' => $data['status'] ?: 'new',
            'priority' => $data['priority'] ?: Lead::PRIORITY_NORMAL,
            'data' => [
                'source' => $data['source'] ?: 'manual_admin',
                'created_from' => 'admin_crm',
            ],
        ]));

        $lead->activities()->create([
            'actor_user_id' => auth()->id(),
            'type' => LeadActivity::TYPE_NOTE,
            'summary' => $lead->wasRecentlyCreated ? 'Lead created' : 'Details added to existing lead',
            'body' => $notes !== '' ? $notes : null,
            'occurred_at' => now(),
            'metadata' => ['created_from' => 'admin_crm'],
        ]);

        $this->showCreateForm = false;
        $this->selectedLeadId = $lead->id;
        $this->loadLeadForm($lead);
        $this->resetActivityForm();

        $this->dispatch('toast', [
            'type' => 'success',
            'title' => $lead->wasRecentlyCreated ? 'Lead created' : 'Existing lead matched by phone',
            'message' => 'The CRM record is ready.',
        ]);
    }

    public function openLead(int $id): void
    {
        $this->assertLeadPipeline();
        $lead = $this->pipelineLeads()->findOrFail($id);
        $this->resetValidation();
        $this->selectedLeadId = $lead->id;
        $this->loadLeadForm($lead);
        $this->resetActivityForm();
    }

    public function closeLead(): void
    {
        $this->selectedLeadId = null;
        $this->resetActivityForm();
    }

    public function saveLead(): void
    {
        $this->assertLeadPipeline();
        $lead = $this->selectedLead;
        if (! $lead) {
            return;
        }

        $data = $this->validateLeadForm(forExistingLead: $lead);
        unset($data['notes']);

        $oldStatus = $lead->status;
        $oldAssignee = $lead->assigned_admin_id;

        $lead->fill($data);
        $lead->save();

        if ($oldStatus !== $lead->status) {
            $this->recordStageChange($lead, $oldStatus, $lead->status);
        }

        if ((int) $oldAssignee !== (int) $lead->assigned_admin_id) {
            $lead->activities()->create([
                'actor_user_id' => auth()->id(),
                'type' => LeadActivity::TYPE_ASSIGNMENT,
                'summary' => 'Owner updated',
                'body' => $lead->assignedAdmin
                    ? 'Assigned to '.$lead->assignedAdmin->name.'.'
                    : 'Lead is now unassigned.',
                'occurred_at' => now(),
            ]);
        }

        $this->loadLeadForm($lead->fresh());

        $this->dispatch('toast', [
            'type' => 'success',
            'title' => 'Saved',
            'message' => 'Lead details updated.',
        ]);
    }

    public function updateStatus(int $leadId, string $status): void
    {
        $this->assertLeadPipeline();
        $lead = $this->pipelineLeads()->findOrFail($leadId);
        if (! array_key_exists($status, $lead->stageOptions())) {
            return;
        }

        $oldStatus = $lead->status;
        $lead->status = $status;

        if (in_array($status, ['contacted', 'outreach', 'meeting_scheduled'], true)) {
            $lead->last_contacted_at ??= now();
        }

        if (in_array($status, ['converted', 'active_referral'], true)) {
            $lead->converted_at ??= now();
        }

        $lead->save();
        $this->recordStageChange($lead, $oldStatus, $status);

        if ($this->selectedLeadId === $lead->id) {
            $this->loadLeadForm($lead->fresh());
        }
    }

    public function moveLeadToStage(int|string|null $leadId, string $status): void
    {
        $this->assertLeadPipeline();
        if (! $leadId) {
            return;
        }

        $lead = $this->pipelineLeads()->findOrFail((int) $leadId);
        if (! array_key_exists($status, $lead->stageOptions())) {
            return;
        }

        $oldStatus = $lead->status;
        $this->updateStatus($lead->id, $status);

        if ($oldStatus !== $status) {
            $this->dispatch('toast', [
                'type' => 'success',
                'title' => 'Stage updated',
                'message' => 'Lead moved to '.$this->stageName($lead, $status).'.',
            ]);
        }
    }

    public function assignToMe(int $leadId): void
    {
        $this->assertLeadPipeline();
        $lead = $this->pipelineLeads()->findOrFail($leadId);
        $lead->forceFill(['assigned_admin_id' => auth()->id()])->save();

        $lead->activities()->create([
            'actor_user_id' => auth()->id(),
            'type' => LeadActivity::TYPE_ASSIGNMENT,
            'summary' => 'Owner updated',
            'body' => 'Assigned to '.auth()->user()?->name.'.',
            'occurred_at' => now(),
        ]);

        if ($this->selectedLeadId === $lead->id) {
            $this->loadLeadForm($lead->fresh());
        }
    }

    public function queueFollowUpCall(): void
    {
        $this->assertLeadPipeline();
        abort_unless(auth()->user()?->canAccessCrm(), 403);

        if (! $lead = $this->selectedLead) {
            return;
        }

        $lead = app(FamilyFollowUpCallService::class)->queue($lead, auth()->user());
        $this->leadForm['next_follow_up_at'] = $lead->next_follow_up_at->format('Y-m-d\TH:i');
        unset($this->selectedLead);

        $this->dispatch('toast', [
            'type' => 'success',
            'title' => 'Follow-up call queued',
            'message' => 'The lead is in the family calling queue. Stage remains '.$lead->stageLabel().'.',
        ]);
    }

    public function logActivity(): void
    {
        $this->assertLeadPipeline();
        $lead = $this->selectedLead;
        if (! $lead) {
            return;
        }

        $validated = $this->validate([
            'activityForm.type' => ['required', Rule::in(array_keys($this->activityTypeOptions()))],
            'activityForm.body' => ['required', 'string', 'max:3000'],
            'activityForm.occurred_at' => ['nullable', 'date'],
            'activityForm.next_follow_up_at' => ['nullable', 'date'],
        ]);

        $activity = $validated['activityForm'];
        $occurredAt = filled($activity['occurred_at'])
            ? Carbon::parse($activity['occurred_at'])
            : now();

        $lead->activities()->create([
            'actor_user_id' => auth()->id(),
            'type' => $activity['type'],
            'summary' => $this->activityTypeOptions()[$activity['type']],
            'body' => trim((string) $activity['body']),
            'occurred_at' => $occurredAt,
        ]);

        if (in_array($activity['type'], [LeadActivity::TYPE_CALL, LeadActivity::TYPE_EMAIL, LeadActivity::TYPE_SMS, LeadActivity::TYPE_MEETING], true)) {
            $lead->last_contacted_at = $occurredAt;
        }

        if (filled($activity['next_follow_up_at'])) {
            $lead->next_follow_up_at = Carbon::parse($activity['next_follow_up_at']);
        }

        $lead->save();
        $this->loadLeadForm($lead->fresh());
        $this->resetActivityForm();
    }

    public function deleteLead(int $leadId): void
    {
        $this->assertLeadPipeline();
        $this->pipelineLeads()->whereKey($leadId)->delete();

        if ($this->selectedLeadId === $leadId) {
            $this->closeLead();
        }

        $this->dispatch('toast', [
            'type' => 'success',
            'title' => 'Deleted',
            'message' => 'Lead deleted.',
        ]);
    }

    public function getSelectedLeadProperty(): ?Lead
    {
        if (in_array($this->pipeline, ['caregivers', Lead::TYPE_ASSESSMENT], true)) {
            return null;
        }

        return $this->selectedLeadId
            ? $this->pipelineLeads()
                ->with(['assignedAdmin:id,name,email', 'activities.actor:id,name,email', 'activities.smsMessage', 'familyAccount.onboarding.welcomeVisit'])
                ->find($this->selectedLeadId)
            : null;
    }

    public function render(): View
    {
        if ($this->pipeline === 'caregivers') {
            abort_unless(auth()->user()?->canAccessCaregiverCrm(), 403);

            return view('livewire.admin.leads-index', [
                'pipelineOptions' => $this->pipelineOptions(),
                'selectedLead' => null,
            ]);
        }

        if ($this->pipeline === Lead::TYPE_ASSESSMENT) {
            $search = trim($this->assessmentSearch);
            $contacts = $this->pipelineLeads()
                ->select(['id', 'name', 'email', 'zip', 'submitted_at', 'data', 'do_not_contact_at'])
                ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $match) use ($search) {
                    $match->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', '%'.Str::lower($search).'%')
                        ->orWhere('zip', 'like', "%{$search}%");
                }))
                ->when($this->assessmentFollowUpsOnly, fn (Builder $query) => $query
                    ->whereNull('do_not_contact_at')->where('data->consent_to_contact', true))
                ->latest('submitted_at')->latest('id')->paginate(25);

            return view('livewire.admin.leads-index', [
                'pipelineOptions' => $this->pipelineOptions(),
                'selectedLead' => null,
                'contacts' => $contacts,
            ]);
        }

        $this->assertLeadPipeline();
        $stageOptions = $this->currentStageOptions();
        $boardQuery = $this->baseQuery(applyStatus: false);
        $boardStageCounts = (clone $boardQuery)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count): int => (int) $count)
            ->all();
        $boardLeads = collect();

        foreach (array_keys($stageOptions) as $stage) {
            $limit = max(
                self::BOARD_STAGE_INITIAL_LIMIT,
                (int) ($this->boardStageLimits[$stage] ?? self::BOARD_STAGE_INITIAL_LIMIT)
            );
            $boardLeads->put(
                $stage,
                (clone $boardQuery)
                    ->where('status', $stage)
                    ->with('assignedAdmin:id,name,email')
                    ->orderByRaw('next_follow_up_at is null')
                    ->orderBy('next_follow_up_at')
                    ->latest('updated_at')
                    ->limit($limit)
                    ->get()
            );
        }

        $leads = $this->baseQuery()
            ->with('assignedAdmin:id,name,email')
            ->when($this->sort === 'next_follow_up_at', function (Builder $query) {
                $query->orderByRaw('next_follow_up_at is null');
            })
            ->orderBy($this->sort, $this->dir)
            ->paginate($this->perPage);

        return view('livewire.admin.leads-index', [
            'admins' => $this->adminOptions(),
            'activityTypeOptions' => $this->activityTypeOptions(),
            'boardLeads' => $boardLeads,
            'boardStageCounts' => $boardStageCounts,
            'leads' => $leads,
            'pipelineOptions' => $this->pipelineOptions(),
            'priorityOptions' => $this->priorityOptions(),
            'selectedLead' => $this->selectedLead,
            'selectedSourceOptions' => $this->sourceOptions($this->selectedLead),
            'sourceOptions' => $this->sourceOptions(),
            'stageOptions' => $stageOptions,
            'stats' => $this->stats(),
        ]);
    }

    private function resetBoardStageLimits(): void
    {
        $this->boardStageLimits = [];
    }

    private function assertLeadPipeline(): void
    {
        abort_unless(in_array($this->pipeline, [Lead::TYPE_FAMILY, Lead::TYPE_REFERRAL], true), 403);
    }

    // Scope ID lookups as well as lists so a writable tab cannot change an assessment contact.
    private function pipelineLeads(): Builder
    {
        return Lead::query()->where('lead_type', $this->pipeline);
    }

    private function exportActivityHistory(Lead $lead): string
    {
        return $lead->activities
            ->map(function (LeadActivity $activity): string {
                $parts = [
                    $this->exportDate($activity->occurred_at ?: $activity->created_at),
                    strtoupper((string) $activity->type),
                    $activity->actor?->name ?: 'System',
                    $activity->summary ?: ucfirst((string) $activity->type),
                ];

                if (filled($activity->body)) {
                    $parts[] = trim((string) $activity->body);
                }

                if (! empty($activity->metadata)) {
                    $parts[] = 'Metadata: '.json_encode(
                        $activity->metadata,
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    );
                }

                return implode(' | ', $parts);
            })
            ->implode("\n");
    }

    private function exportDate(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? Carbon::instance($value)->format('Y-m-d H:i:s T') : '';
    }

    private function csvCell(mixed $value): string
    {
        $cell = str_replace(["\r\n", "\r"], "\n", (string) ($value ?? ''));

        return preg_match('/^[=+\-@\t]/u', $cell) === 1 ? "'".$cell : $cell;
    }

    private function baseQuery(bool $applyStatus = true): Builder
    {
        $query = $this->pipelineLeads();

        if ($applyStatus && $this->status !== 'all') {
            $query->where('status', $this->status);
        }

        if ($this->assigned === 'me') {
            $query->where('assigned_admin_id', auth()->id());
        } elseif ($this->assigned === 'unassigned') {
            $query->whereNull('assigned_admin_id');
        } elseif ($this->assigned !== 'all') {
            $query->where('assigned_admin_id', (int) $this->assigned);
        }

        if ($this->source !== 'all') {
            $query->where('source', $this->source);
        }

        if ($this->priority !== 'all') {
            $query->where('priority', $this->priority);
        }

        $q = trim($this->q);
        if ($q !== '') {
            $qLower = Str::lower($q);
            $query->where(function (Builder $sub) use ($q, $qLower) {
                $sub->where('email', 'like', "%{$qLower}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('name', 'like', "%{$q}%")
                    ->orWhere('company', 'like', "%{$q}%")
                    ->orWhere('contact_role', 'like', "%{$q}%")
                    ->orWhere('location', 'like', "%{$q}%")
                    ->orWhere('zip', 'like', "%{$q}%")
                    ->orWhere('source_detail', 'like', "%{$q}%");
            });
        }

        return $query;
    }

    /** @return array<string, mixed> */
    private function validateLeadForm(?Lead $forExistingLead = null): array
    {
        $stageKeys = array_keys($forExistingLead?->stageOptions() ?? $this->currentStageOptions());
        $adminIds = array_keys($this->adminOptions());

        $validated = $this->validate([
            'leadForm.name' => ['required', 'string', 'max:160'],
            'leadForm.email' => ['nullable', 'email', 'max:160'],
            'leadForm.phone' => ['nullable', 'string', 'max:40'],
            'leadForm.company' => ['nullable', 'string', 'max:180'],
            'leadForm.contact_role' => ['nullable', 'string', 'max:120'],
            'leadForm.location' => ['nullable', 'string', 'max:160'],
            'leadForm.zip' => ['nullable', 'string', 'max:20'],
            'leadForm.status' => ['required', Rule::in($stageKeys)],
            'leadForm.priority' => ['required', Rule::in(array_keys($this->priorityOptions()))],
            'leadForm.source' => ['nullable', 'string', 'max:80', Rule::in(array_keys($this->sourceOptions($forExistingLead)))],
            'leadForm.source_detail' => ['nullable', 'string', 'max:255'],
            'leadForm.assigned_admin_id' => ['nullable', Rule::in($adminIds)],
            'leadForm.last_contacted_at' => ['nullable', 'date'],
            'leadForm.next_follow_up_at' => ['nullable', 'date'],
            'leadForm.closed_reason' => ['nullable', 'string', 'max:255'],
            'leadForm.notes' => ['nullable', 'string', 'max:3000'],
        ], [], [
            'leadForm.name' => 'contact name', 'leadForm.email' => 'email', 'leadForm.phone' => 'phone',
            'leadForm.company' => 'organization', 'leadForm.contact_role' => 'role / relationship',
            'leadForm.location' => 'city / area', 'leadForm.zip' => 'ZIP', 'leadForm.status' => 'stage',
            'leadForm.priority' => 'priority', 'leadForm.source' => 'source', 'leadForm.source_detail' => 'source detail',
            'leadForm.assigned_admin_id' => 'owner', 'leadForm.last_contacted_at' => 'last contacted date',
            'leadForm.next_follow_up_at' => 'next follow-up date', 'leadForm.closed_reason' => 'closed reason',
            'leadForm.notes' => 'notes',
        ]);

        $data = $validated['leadForm'];

        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = trim($value) !== '' ? trim($value) : null;
            }
        }

        $data['assigned_admin_id'] = filled($data['assigned_admin_id']) ? (int) $data['assigned_admin_id'] : null;
        $data['last_contacted_at'] = filled($data['last_contacted_at']) ? Carbon::parse($data['last_contacted_at']) : null;
        $data['next_follow_up_at'] = filled($data['next_follow_up_at']) ? Carbon::parse($data['next_follow_up_at']) : null;

        return $data;
    }

    private function loadLeadForm(?Lead $lead = null): void
    {
        $lead ??= $this->selectedLead;

        if (! $lead) {
            $this->resetLeadForm();

            return;
        }

        $this->leadForm = [
            'name' => (string) $lead->name,
            'email' => (string) $lead->email,
            'phone' => (string) $lead->phone,
            'company' => (string) $lead->company,
            'contact_role' => (string) $lead->contact_role,
            'location' => (string) $lead->location,
            'zip' => (string) $lead->zip,
            'status' => (string) $lead->status,
            'priority' => (string) ($lead->priority ?: Lead::PRIORITY_NORMAL),
            'source' => (string) ($lead->source ?: ''),
            'source_detail' => (string) $lead->source_detail,
            'assigned_admin_id' => $lead->assigned_admin_id ? (string) $lead->assigned_admin_id : '',
            'last_contacted_at' => $lead->last_contacted_at?->format('Y-m-d\TH:i') ?? '',
            'next_follow_up_at' => $lead->next_follow_up_at?->format('Y-m-d\TH:i') ?? '',
            'closed_reason' => (string) $lead->closed_reason,
            'notes' => '',
        ];
    }

    private function resetLeadForm(): void
    {
        $this->leadForm = [
            'name' => '',
            'email' => '',
            'phone' => '',
            'company' => '',
            'contact_role' => '',
            'location' => '',
            'zip' => '',
            'status' => 'new',
            'priority' => Lead::PRIORITY_NORMAL,
            'source' => '',
            'source_detail' => '',
            'assigned_admin_id' => '',
            'last_contacted_at' => '',
            'next_follow_up_at' => '',
            'closed_reason' => '',
            'notes' => '',
        ];
    }

    private function resetActivityForm(): void
    {
        $this->activityForm = [
            'type' => LeadActivity::TYPE_NOTE,
            'body' => '',
            'occurred_at' => now()->format('Y-m-d\TH:i'),
            'next_follow_up_at' => '',
        ];
    }

    private function recordStageChange(Lead $lead, string $oldStatus, string $newStatus): void
    {
        if ($oldStatus === $newStatus) {
            return;
        }

        $lead->activities()->create([
            'actor_user_id' => auth()->id(),
            'type' => LeadActivity::TYPE_STAGE_CHANGE,
            'summary' => 'Stage changed',
            'body' => sprintf('Moved from %s to %s.', $this->stageName($lead, $oldStatus), $this->stageName($lead, $newStatus)),
            'occurred_at' => now(),
            'metadata' => ['from' => $oldStatus, 'to' => $newStatus],
        ]);
    }

    private function stageName(Lead $lead, string $stage): string
    {
        return $lead->stageOptions()[$stage] ?? str($stage)->replace('_', ' ')->title()->toString();
    }

    /** @return array<string, string> */
    public function currentStageOptions(): array
    {
        return $this->pipeline === Lead::TYPE_REFERRAL ? Lead::REFERRAL_STAGES : Lead::FAMILY_STAGES;
    }

    /** @return array<string, string> */
    private function pipelineOptions(): array
    {
        $options = [
            Lead::TYPE_FAMILY => 'Family / care receiver leads',
            Lead::TYPE_REFERRAL => 'Referral source recruiting',
            Lead::TYPE_ASSESSMENT => 'Assessments',
        ];
        if (auth()->user()?->canAccessCaregiverCrm()) {
            $options['caregivers'] = 'Caregivers';
        }

        return $options;
    }

    /** @return array<string, string> */
    private function priorityOptions(): array
    {
        return [
            Lead::PRIORITY_LOW => 'Low',
            Lead::PRIORITY_NORMAL => 'Normal',
            Lead::PRIORITY_HIGH => 'High',
            Lead::PRIORITY_URGENT => 'Urgent',
        ];
    }

    /** @return array<string, string> */
    private function sourceOptions(?Lead $existingLead = null): array
    {
        $options = [
            'manual_admin' => 'Manual entry',
            'manual_crm' => 'Manual family lead',
            'facebook_lead_ad' => 'Facebook lead ad',
            'facebook_lead_ads' => 'Facebook lead ads',
            'meta_lead_ads' => 'Meta lead ads',
            'google_sheet' => 'Google Sheets',
            'callback_page' => 'Callback page',
            'voice_agent' => 'Voice agent',
            'website' => 'Website form',
            'website_signup' => 'Website signup',
            'phone' => 'Phone call',
            'email' => 'Email',
            'pcp_outreach' => 'PCP outreach',
            'case_manager' => 'Case manager',
            'hospital' => 'Hospital / discharge',
            'community_event' => 'Community event',
            'sdr_import' => 'SDR call list',
            'referral' => 'Referral',
            'other' => 'Other',
        ];

        // Imports can carry custom source names. Preserve the saved value without
        // accepting arbitrary new source values from the submitted form.
        if ($existingLead && filled($existingLead->source)) {
            $options[$existingLead->source] ??= $existingLead->sourceLabel();
        }

        return $options;
    }

    /** @return array<string, string> */
    private function activityTypeOptions(): array
    {
        return [
            LeadActivity::TYPE_NOTE => 'Note',
            LeadActivity::TYPE_CALL => 'Call',
            LeadActivity::TYPE_EMAIL => 'Email',
            LeadActivity::TYPE_SMS => 'SMS',
            LeadActivity::TYPE_MEETING => 'Meeting',
        ];
    }

    /** @return array<int, string> */
    private function adminOptions(): array
    {
        return User::query()
            ->where(function (Builder $query) {
                $query->whereIn('role', ['admin', 'sales', 'sdr']);
            })
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<string, int> */
    private function stats(): array
    {
        $base = $this->pipelineLeads();

        $closedStages = $this->pipeline === Lead::TYPE_REFERRAL
            ? ['active_referral', 'not_fit', 'lost', 'closed']
            : ['converted', 'lost', 'closed'];

        return [
            'total' => (clone $base)->count(),
            'open' => (clone $base)->whereNotIn('status', $closedStages)->count(),
            'due' => (clone $base)
                ->whereNotNull('next_follow_up_at')
                ->where('next_follow_up_at', '<=', now())
                ->whereNotIn('status', $closedStages)
                ->count(),
            'unassigned' => (clone $base)->whereNull('assigned_admin_id')->count(),
            'converted' => (clone $base)->whereIn('status', $this->pipeline === Lead::TYPE_REFERRAL ? ['active_referral'] : ['converted'])->count(),
        ];
    }

    public function stageBadgeClass(string $status): string
    {
        return match ($status) {
            'new' => 'bg-blue-50 text-blue-700 ring-blue-100',
            'contacted', 'outreach', 'meeting_scheduled', 'intake_scheduled' => 'bg-amber-50 text-amber-700 ring-amber-100',
            'qualified', 'active_referral', 'converted' => 'bg-emerald-50 text-emerald-700 ring-emerald-100',
            'lost', 'not_fit', 'closed' => 'bg-slate-100 text-slate-700 ring-slate-200',
            default => 'bg-indigo-50 text-indigo-700 ring-indigo-100',
        };
    }

    public function priorityBadgeClass(?string $priority): string
    {
        return match ($priority) {
            Lead::PRIORITY_URGENT => 'bg-rose-50 text-rose-700 ring-rose-100',
            Lead::PRIORITY_HIGH => 'bg-orange-50 text-orange-700 ring-orange-100',
            Lead::PRIORITY_LOW => 'bg-slate-50 text-slate-600 ring-slate-200',
            default => 'bg-sky-50 text-sky-700 ring-sky-100',
        };
    }
}
