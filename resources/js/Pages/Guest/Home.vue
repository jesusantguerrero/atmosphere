<template>
    <JetAuthenticationCard>
        <template #logo>
            <JetAuthenticationCardLogo />
        </template>

        <div class="flex flex-col gap-4 text-sm text-body-1">
            <h1 class="text-lg font-bold text-body">
                {{ $t('Nothing has been shared with you yet') }}
            </h1>
            <p>
                {{ owner
                    ? $t('When {owner} shares a profile of {household} with you, it shows up here and in the Loger app.', { owner, household })
                    : $t('When someone shares a profile of {household} with you, it shows up here and in the Loger app.', { household }) }}
            </p>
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
    }>()
</script>
