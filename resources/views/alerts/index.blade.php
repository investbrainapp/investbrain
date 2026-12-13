<x-layouts.app>
    <div x-data class="max-w-7xl mx-auto sm:px-6 lg:px-8">

        <x-ui.modal
            key="alert-form"
            title="{{ __('Alert') }}"
            box-class="max-w-2xl max-h-[90vh] overflow-y-auto!"
        >
            @livewire('alert-form')
        </x-ui.modal>

        <x-ui.toolbar title="{{ __('Alerts') }}">
            <x-ui.flex-spacer />

            <x-ui.button
                label="{{ __('New alert') }}"
                icon="o-plus"
                class="btn-sm btn-primary whitespace-nowrap"
                @click="$dispatch('new-alert'); $dispatch('open-alert-form')"
            />
        </x-ui.toolbar>

        @livewire('tables.alerts-table')

    </div>
</x-layouts.app>
