<?php

namespace App\Livewire\Partner;

use App\Models\PartnerLead;
use App\Models\PartnerProfile;
use App\Services\Partners\PartnerCrmService;
use App\Services\Partners\PartnerCrmSummary;
use App\Support\PartnerCrmOptions;
use App\Support\StaffAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class Leads extends Component
{
    use WithPagination;

    public string $search = '';

    public string $categoryFilter = '';

    public string $statusFilter = '';

    public string $sourceFilter = '';

    public string $followUpFilter = '';

    public string $viewMode = 'list';

    #[Locked]
    public ?int $selectedId = null;

    public string $statusDraft = 'new';

    public string $followUpOn = '';

    public string $noteBody = '';

    public bool $showLeadForm = false;

    #[Locked]
    public ?int $editingManualId = null;

    public array $manualForm = [];

    #[Locked]
    public array $columnLimits = [];

    #[Locked]
    public int $activityLimit = 50;

    protected $queryString = [
        'search' => ['except' => ''],
        'categoryFilter' => ['except' => '', 'as' => 'category'],
        'statusFilter' => ['except' => '', 'as' => 'status'],
        'sourceFilter' => ['except' => '', 'as' => 'source'],
        'followUpFilter' => ['except' => '', 'as' => 'followup'],
        'viewMode' => ['except' => 'list', 'as' => 'view'],
    ];

    public function boot(): void
    {
        $this->profile();
    }

    public function mount(): void
    {
        if (request()->integer('lead') > 0) {
            $this->selectLead(request()->integer('lead'));
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'categoryFilter', 'statusFilter', 'sourceFilter', 'followUpFilter', 'viewMode'], true)) {
            $this->resetPage();
            $this->reset('columnLimits');
        }
    }

    public function clearFilters(): void
    {
        $this->profile();
        $this->reset('search', 'categoryFilter', 'statusFilter', 'sourceFilter', 'followUpFilter', 'columnLimits');
        $this->resetPage();
    }

    public function selectLead(int $id): void
    {
        $lead = $this->profile()->leads()->findOrFail($id);
        $this->reset('showLeadForm', 'editingManualId', 'manualForm', 'noteBody', 'activityLimit');
        $this->selectedId = $lead->id;
        $this->syncDetails($lead);
        $this->resetValidation();
        $this->dispatch('crm-panel-opened');
    }

    public function closeLead(): void
    {
        $this->profile();
        $this->reset('selectedId', 'statusDraft', 'followUpOn', 'noteBody', 'showLeadForm', 'editingManualId', 'manualForm', 'activityLimit');
        $this->resetValidation();
    }

    public function changeStatus(int $id, string $status): void
    {
        $lead = $this->validated(fn () => app(PartnerCrmService::class)->updateStatus(auth()->user(), $id, $status), ['sales_status' => 'statusDraft']);
        if ($this->selectedId === $lead->id) {
            $this->statusDraft = $lead->sales_status;
        }
        $this->resetValidation('statusDraft');
        session()->flash('crmStatus', $lead->contact_name.' moved to '.$lead->statusLabel().'.');
    }

    public function saveStatus(): void
    {
        $this->changeStatus($this->selectedLead()->id, $this->statusDraft);
    }

    public function saveFollowUp(): void
    {
        $lead = $this->selectedLead();
        $lead = $this->validated(fn () => app(PartnerCrmService::class)->updateFollowUp(auth()->user(), $lead->id, $this->followUpOn ?: null), ['follow_up_on' => 'followUpOn']);
        $this->followUpOn = $lead->follow_up_on?->format('Y-m-d') ?? '';
        $this->resetValidation('followUpOn');
        session()->flash('crmStatus', $this->followUpOn === '' ? 'Follow-up date cleared.' : 'Follow-up date saved.');
    }

    public function addNote(): void
    {
        $lead = $this->selectedLead();
        $this->validated(fn () => app(PartnerCrmService::class)->addNote(auth()->user(), $lead->id, $this->noteBody), ['note' => 'noteBody']);
        $this->reset('noteBody');
        $this->resetValidation('noteBody');
        session()->flash('crmStatus', 'Note added.');
    }

    public function openCreate(): void
    {
        $profile = $this->profile();
        $this->closeLead();
        $this->manualForm = array_fill_keys(['contact_name', 'contact_email', 'contact_phone', 'category', 'location', 'zip', 'service_context'], '');
        $this->manualForm['category'] = $profile->categories[0] ?? 'other';
        $this->showLeadForm = true;
        $this->dispatch('crm-panel-opened');
    }

    public function openEditManual(): void
    {
        $lead = $this->selectedLead();
        abort_unless($lead->isManual(), 403);
        $this->editingManualId = $lead->id;
        $this->manualForm = [];
        foreach (['contact_name', 'contact_email', 'contact_phone', 'category', 'location', 'zip', 'service_context'] as $field) {
            $this->manualForm[$field] = (string) ($lead->{$field} ?? '');
        }
        $this->showLeadForm = true;
        $this->resetValidation();
        $this->dispatch('crm-panel-opened');
    }

    public function closeLeadForm(): void
    {
        $this->profile();
        $this->reset('showLeadForm', 'editingManualId', 'manualForm');
        $this->resetValidation();
        if ($this->selectedId) {
            $this->dispatch('crm-panel-opened');
        }
    }

    public function saveManualLead(): void
    {
        $this->profile();
        abort_unless($this->showLeadForm, 404);
        $editing = $this->editingManualId !== null;
        $service = app(PartnerCrmService::class);
        $lead = $this->validated(
            fn () => $editing
                ? $service->updateManual(auth()->user(), $this->editingManualId, $this->manualForm)
                : $service->createManual(auth()->user(), $this->manualForm),
            [], 'manualForm.',
        );
        $this->selectLead($lead->id);
        session()->flash('crmStatus', $editing ? 'Lead details updated.' : 'Your lead was added. No credits used.');
    }

    public function loadMoreColumn(string $status): void
    {
        $this->profile();
        abort_unless(array_key_exists($status, PartnerCrmOptions::statuses()), 404);
        $this->columnLimits[$status] = ($this->columnLimits[$status] ?? 20) + 20;
    }

    public function loadMoreActivities(): void
    {
        $this->selectedLead();
        $this->activityLimit += 50;
    }

    public function render()
    {
        $profile = $this->profile();
        $query = $this->filteredQuery($profile);
        $boardColumns = [];
        $boardCounts = [];
        if ($this->viewMode === 'board') {
            $boardCounts = (clone $query)->selectRaw('sales_status, COUNT(*) AS aggregate')->groupBy('sales_status')->pluck('aggregate', 'sales_status')->all();
            foreach (PartnerCrmOptions::statuses() as $status => $label) {
                $boardColumns[$status] = (clone $query)->where('sales_status', $status)
                    ->latest('assigned_at')->latest('id')->limit($this->columnLimits[$status] ?? 20)->get();
                $boardCounts[$status] = (int) ($boardCounts[$status] ?? 0);
            }
        }
        $selectedLead = $this->selectedId ? $profile->leads()->findOrFail($this->selectedId) : null;
        $leads = (clone $query)->latest('assigned_at')->latest('id')->paginate(20);
        // Moving the final card off a filtered page must not leave an empty page.
        if ($leads->currentPage() > $leads->lastPage()) {
            $this->setPage($leads->lastPage());
            $leads = (clone $query)->latest('assigned_at')->latest('id')->paginate(20, ['*'], 'page', $leads->lastPage());
        }
        $activities = $selectedLead
            ? $selectedLead->activities()->with('user:id,name')->reorder()->latest('created_at')->latest('id')->limit($this->activityLimit + 1)->get()
            : collect();

        return view('livewire.partner.leads', [
            'profile' => $profile,
            'leads' => $leads,
            'totalCount' => $profile->leads()->count(),
            'remainingCredits' => $profile->remainingLeadCredits(),
            'categories' => PartnerCrmOptions::categories(),
            'statuses' => PartnerCrmOptions::statuses(),
            'origins' => PartnerCrmOptions::origins(),
            'crmStats' => app(PartnerCrmSummary::class)->for($profile),
            'boardColumns' => $boardColumns,
            'boardCounts' => $boardCounts,
            'selectedLead' => $selectedLead,
            'activities' => $activities->take($this->activityLimit),
            'activitiesTruncated' => $activities->count() > $this->activityLimit,
            'today' => now()->toDateString(),
        ]);
    }

    private function filteredQuery(PartnerProfile $profile): Builder
    {
        $query = $profile->leads()->getQuery();
        $search = mb_substr(trim($this->search), 0, 200);
        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                foreach (['contact_name', 'contact_email', 'contact_phone', 'location', 'zip'] as $column) {
                    $query->orWhere($column, 'like', '%'.$search.'%');
                }
            });
        }
        foreach (['categoryFilter' => 'category', 'statusFilter' => 'sales_status', 'sourceFilter' => 'origin'] as $property => $column) {
            if ($property === 'statusFilter' && $this->statusFilter === 'active') {
                $query->active();

                continue;
            }
            if ($this->{$property} !== '') {
                $query->where($column, $this->{$property});
            }
        }
        if (in_array($this->followUpFilter, ['due', 'today', 'overdue'], true)) {
            $operator = ['due' => '<=', 'today' => '=', 'overdue' => '<'][$this->followUpFilter];
            $query->active()->whereDate('follow_up_on', $operator, now()->toDateString());
        }

        return $query;
    }

    private function selectedLead(): PartnerLead
    {
        abort_unless($this->selectedId !== null, 404);

        return $this->profile()->leads()->findOrFail($this->selectedId);
    }

    private function profile(): PartnerProfile
    {
        $user = auth()->user()?->fresh();
        abort_unless($user?->role === 'partner' && StaffAccess::allowsUser($user), 403);

        return PartnerProfile::query()->where('user_id', $user->id)->firstOrFail();
    }

    private function syncDetails(PartnerLead $lead): void
    {
        $this->statusDraft = $lead->sales_status;
        $this->followUpOn = $lead->follow_up_on?->format('Y-m-d') ?? '';
    }

    private function validated(callable $action, array $fields = [], string $prefix = ''): mixed
    {
        try {
            return $action();
        } catch (ValidationException $exception) {
            $messages = [];
            foreach ($exception->errors() as $field => $errors) {
                $messages[$fields[$field] ?? $prefix.$field] = $errors;
            }
            throw ValidationException::withMessages($messages);
        }
    }
}
