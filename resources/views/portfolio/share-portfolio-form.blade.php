<?php

use App\Models\Portfolio;
use App\Traits\Toast;
use App\Traits\WithTrimStrings;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Rule;
use Livewire\Volt\Component;
use Livewire\Attributes\Locked;

new class extends Component
{
    use Toast;
    use WithTrimStrings;

    // props
    public ?Portfolio $portfolio = null;

    #[Rule('required|string|email')]
    public string $emailAddress;

    #[Rule('sometimes|boolean')]
    public bool $fullAccess = false;

    public array $permissions;

    public bool $confirmingAccessDeletion = false;

    #[Locked]
    public ?string $deletingAccessFor = null;

    // methods
    /**
     * Livewire restores the portfolio from the page without checking access, so check it again on every later
     * request: a member removed from the portfolio mustn't keep reading it from a page they left open.
     */
    public function hydrate(): void
    {
        if (isset($this->portfolio)) {
            $this->authorize('readOnly', $this->portfolio);
        }
    }

    public function mount()
    {
        if (! $this->portfolio) {
            $this->permissions = [
                auth()->user()->id => [
                    'owner' => true,
                    'full_access' => false,
                ],
            ];

        } else {

            $this->loadPermissions();
        }
    }

    /**
     * Rebuild the permissions state from the portfolio's current pivot data
     */
    protected function loadPermissions(): void
    {
        $this->permissions = collect($this->portfolio->users)->mapWithKeys(function ($user) {
            return [
                $user->id => [
                    'owner' => (int) $user->pivot->owner,
                    'full_access' => (int) $user->pivot->full_access,
                ],
            ];
        })->toArray();
    }

    public function updatedPermissions(mixed $value, ?string $key = null)
    {
        $this->authorize('fullAccess', $this->portfolio);

        [$userId, $attribute] = array_pad(explode('.', (string) $key, 2), 2, null);

        $member = $this->portfolio->users()->find($userId);

        // only a shared user's full access can change here, never ownership
        abort_unless($attribute === 'full_access' && $member && ! $member->pivot->owner, 403);

        $this->portfolio->users()->updateExistingPivot($userId, ['full_access' => (bool) $value]);

        $this->portfolio->refresh();

        $this->loadPermissions();

        $this->success(__('Updated user\'s access permission to portfolio'));
    }

    public function deleteUser(string $userId, bool $confirmed = false)
    {
        $this->authorize('fullAccess', $this->portfolio);

        $member = $this->portfolio->users()->find($userId);

        // look the member up rather than comparing ids as strings, which another spelling of the owner's id gets past
        abort_unless($member && ! $member->pivot->owner, 403);

        if (! $confirmed) {
            $this->deletingAccessFor = $member->id;
            $this->confirmingAccessDeletion = true;

            return;
        }

        unset($this->permissions[$member->id]);

        $this->portfolio->unShare($member->id);

        $this->portfolio->refresh();

        $this->success(__('Removed user\'s access to portfolio'));

        // reset
        $this->confirmingAccessDeletion = false;
        $this->deletingAccessFor = null;
    }

    public function addUser()
    {
        $this->authorize('fullAccess', $this->portfolio);

        $this->validate();

        // each share emails the address, so limit how many invitations one user can send
        if (! RateLimiter::attempt('share:'.auth()->id(), 10, fn () => null)) {
            $this->error(__('Hang on! You\'re doing that too much.'));

            return;
        }

        $this->portfolio->share($this->emailAddress, $this->fullAccess);

        $this->success(__('Shared portfolio with user'));
        $this->portfolio->refresh();

        $this->loadPermissions();

        $this->dispatch('toggle-add-user-modal');

        $this->emailAddress = '';
        $this->fullAccess = false;
    }
}; ?>

<div class="">
    <label class="pt-0 label label-text font-semibold">
        <span>{{ __('People with access') }}</span>
    </label>

    <div class="border-primary border rounded-md px-2 py-5 mb-2 max-h-[20rem] overflow-y-scroll">
        @if ($portfolio?->owner)
        <x-ui.list-item 
            :item="$portfolio->owner" 
            avatar="profile_photo_url" 
            no-separator
            no-hover 
            class="!-my-2 rounded"
        >
            <x-slot:value>
            
                {{ $portfolio->owner->name }}

                @if (auth()->user()->id == $portfolio->owner->id) 
                    ({{ __('you') }})
                @endif
            </x-slot:value>
            <x-slot:sub-value>
                {{ __('Owner') }}
            </x-slot:sub-value>
        </x-ui.list-item>
        @endif

        <div>
        @foreach (collect($portfolio?->users)->where('pivot.owner', '!=', 1) as $user)
            <x-ui.list-item 
                :item="$user" 
                avatar="profile_photo_url" 
                no-separator
                class="!-my-2 rounded"
                x-data="{ loading: false, timeout: null }"
                wire:key="shared-user-{{ $user->id }}"
            >

                <x-slot:value>
                    {{ $user->name }}

                    @if (auth()->user()->id == $user->id) 
                        ({{ __('you') }})
                    @endif
                </x-slot:value>
                <x-slot:sub-value>
                    {{ $user->email }}

                </x-slot:sub-value>
                <x-slot:actions>
                    @if (auth()->user()->id != $user->id) 
                    <x-ui.select 
                        class="cursor-pointer select-ghost border-none focus:outline-none focus:ring-0"
                        :options="[['id' => 0, 'name' => __('Read only')], ['id' => 1, 'name' => __('Full access')]]"
                        wire:model.live.number="permissions.{{ $user->id }}.full_access"
                    />
                    
                    <x-ui.button 
                        class="btn-sm btn-ghost btn-circle" 
                        wire:click="deleteUser('{{ $user->id }}')"
                        spinner="deleteUser('{{ $user->id }}')"
                        title="{{ __('Remove Access') }}"
                    >
                        <x-ui.icon name="o-x-mark" class="w-4" />
                    </x-ui.button>      
                    @endif
                </x-slot:actions>
            </x-ui.list-item>
        @endforeach
        </div>

        <x-ui.confirmation-modal wire:model.live="confirmingAccessDeletion">
            <x-slot:title>
                {{ __('Remove Access') }}
            </x-slot:title>
    
            <x-slot name="content">
                {{ __('By removing this person\'s access, they will no longer be able to view this portfolio. They will lose access immediately.') }}
            </x-slot>
    
            <x-slot name="footer">
                <x-ui.button class="btn-outline" wire:click="$toggle('confirmingAccessDeletion')" wire:loading.attr="disabled">
                    {{ __('Cancel') }}
                </x-secondary-button>
    
                <x-ui.button class="ms-3 btn-error text-white" wire:click="deleteUser('{{ $this->deletingAccessFor }}', true)" spinner="deleteUser" wire:loading.attr="disabled">
                    {{ __('Remove Access') }}
                </x-ui.button>
            </x-slot>
        </x-ui.confirmation-modal>

        <x-ui.modal 
            key="add-user-modal"
            title="{{ __('Share Portfolio') }}"
        >
            <div class="" x-data="{  }">
                <x-ui.form wire:submit="addUser" class="">
            
                    <x-ui.input 
                        label="Email" 
                        icon="o-envelope" 
                        placeholder="{{ __('Type an email address to share portfolio') }}"
                        wire:model="emailAddress" 
                        type="email"
                        required
                    />
                
                    <x-ui.toggle 
                        class="mt-2"
                        label="{{ __('Grant full access') }}" 
                        wire:model="fullAccess" 
                        hint="{{ __('Allow this user to manage portfolio details and create or update transactions') }}"
                        right
                    />
                    
                    <x-slot:actions>
                    
                        <x-ui.button 
                            label="{{ __('Share') }}" 
                            title="{{ __('Share Portfolio') }}"
                            type="submit" 
                            icon="o-paper-airplane" 
                            class="btn-primary" 
                            spinner="addUser"
                        />
                    </x-slot:actions>
                </x-ui.form>
        
            </div>
            
        </x-ui.modal>

        <x-ui.button class="btn-sm block mt-4" @click="$dispatch('toggle-add-user-modal')">
            {{ __('Add People') }}
        </x-ui.button>
    </div>
</div>