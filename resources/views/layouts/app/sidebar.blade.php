<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                <flux:sidebar.group :heading="__('Platform')" class="grid">
                    <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        {{ __('Dashboard') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="chat-bubble-left-right" :href="route('chat')" :current="request()->routeIs('chat')" wire:navigate>
                        {{ __('Chat') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="cake" :href="route('meals')" :current="request()->routeIs('meals')" wire:navigate>
                        {{ __('Meals') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="shopping-cart" :href="route('lists')" :current="request()->routeIs('lists')" wire:navigate>
                        {{ __('Shopping') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="book-open" :href="route('recipes')" :current="request()->routeIs('recipes*')" wire:navigate>
                        {{ __('Recipes') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="home" :href="route('household')" :current="request()->routeIs('household')" wire:navigate>
                        {{ __('Household') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>
            </flux:sidebar.nav>

            <flux:spacer />

            <flux:sidebar.nav>
                <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm" data-test="signed-in-user">
                    <flux:avatar size="sm" :name="auth()->user()->name" :initials="auth()->user()->initials()" />

                    <div class="grid flex-1 leading-tight">
                        <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                        <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                    </div>
                </div>

                <flux:sidebar.item icon="cog" :href="route('profile.edit')" :current="request()->routeIs('profile.edit', 'security.edit', 'appearance.edit', 'calendars.edit', 'api-tokens.edit')" wire:navigate>
                    {{ __('Settings') }}
                </flux:sidebar.item>

                <form method="POST" action="{{ route('logout') }}" class="w-full">
                    @csrf
                    <flux:sidebar.item
                        as="button"
                        type="submit"
                        icon="arrow-right-start-on-rectangle"
                        class="cursor-pointer"
                        data-test="logout-button"
                    >
                        {{ __('Log out') }}
                    </flux:sidebar.item>
                </form>
            </flux:sidebar.nav>
        </flux:sidebar>

        <!-- Mobile Header -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
