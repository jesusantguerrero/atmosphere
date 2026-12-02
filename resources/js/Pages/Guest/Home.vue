<template>
    <JetAuthenticationCard>
        <template #logo>
            <JetAuthenticationCardLogo />
        </template>

        <div class="flex flex-col gap-4 text-sm text-body-1">
            <h1 class="text-lg font-bold text-body">
                {{ $t('Your access is in the Loger app') }}
            </h1>
            <p>
                {{ owner
                    ? $t('{owner} shared part of {household} with you.', { owner, household })
                    : $t('Part of {household} was shared with you.', { household }) }}
                {{ $t('Open the Loger app on your phone with this same account to see it.') }}
            </p>
            <ul v-if="profiles.length" class="flex flex-wrap gap-2">
                <li v-for="profile in profiles" :key="profile" class="rounded-full bg-base-lvl-2 px-3 py-1 font-semibold text-body">
                    {{ profile }}
                </li>
            </ul>
            <div class="mt-2 flex items-center justify-between">
                <Link :href="route('profile.show')" class="underline hover:text-body">{{ $t('My account') }}</Link>
                <Link :href="route('logout')" method="post" as="button" class="underline hover:text-body">{{ $t('Log Out') }}</Link>
            </div>
        </div>
    </JetAuthenticationCard>
</template>

<script setup lang="ts">
    import JetAuthenticationCard from '@/Components/atoms/AuthenticationCard.vue'
    import JetAuthenticationCardLogo from '@/Components/atoms/AuthenticationCardLogo.vue'
    import { Link } from '@inertiajs/vue3'

    defineProps<{
        household: string
        owner: string | null
        profiles: string[]
    }>()
</script>
