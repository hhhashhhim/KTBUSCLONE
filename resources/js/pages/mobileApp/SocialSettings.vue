<template>
    <form class="ma-form" @submit.prevent="save">
        <fieldset :disabled="loading || saving || stale || !editable">
            <legend>Socials</legend>
            <p v-if="loading" role="status">Loading social links…</p>
            <template v-if="links">
                <p class="ma-muted">Enter a username or link, then select Show in app. Passengers see the review link for their device.</p>
                <div class="ma-grid">
                    <div v-for="channel in channels" :key="channel.key" class="ma-field">
                        <label :for="'ma-social-' + channel.key">
                            <i v-if="channel.icon" :class="channel.icon" class="mr-1" aria-hidden="true"></i>
                            <svg v-else class="mr-1" width="1em" height="1em" viewBox="0 0 448 512" fill="currentColor" aria-hidden="true">
                                <!-- TikTok icon, Font Awesome Free 5.15.4 by Fonticons, Inc. https://fontawesome.com/license/free (CC BY 4.0) -->
                                <path d="M448,209.91a210.06,210.06,0,0,1-122.77-39.25V349.38A162.55,162.55,0,1,1,185,188.31V278.2a74.62,74.62,0,1,0,52.23,71.18V0l88,0a121.18,121.18,0,0,0,1.86,22.17h0A122.18,122.18,0,0,0,381,102.39a121.43,121.43,0,0,0,67,20.14Z" />
                            </svg>
                            {{ channel.label }}
                        </label>
                        <input :id="'ma-social-' + channel.key" v-model.trim="links[channel.key].url"
                            class="form-control" type="text" maxlength="2048" :placeholder="channel.hint"
                            :required="links[channel.key].enabled"
                            :aria-invalid="!!fields['links.' + channel.key + '.url']"
                            :aria-describedby="fields['links.' + channel.key + '.url'] ? 'ma-social-error-' + channel.key : null">
                        <small v-if="fields['links.' + channel.key + '.url']" :id="'ma-social-error-' + channel.key"
                            class="text-danger" role="alert">{{ fields['links.' + channel.key + '.url'][0] }}</small>
                        <label class="ma-check">
                            <input type="checkbox" v-model="links[channel.key].enabled" :aria-label="'Show ' + channel.label + ' in app'">
                            <span>Show in app</span>
                        </label>
                    </div>
                </div>
                <template v-if="editable">
                    <div class="ma-field mt-3 mb-3">
                        <label for="ma-social-reason">Reason for this change</label>
                        <input id="ma-social-reason" v-model.trim="reason" class="form-control" required minlength="3" maxlength="1000">
                    </div>
                    <button class="btn btn-success" :disabled="!canSave">{{ saving ? 'Saving…' : 'Save social links' }}</button>
                </template>
            </template>
        </fieldset>
        <div v-if="error" class="ma-error" role="alert">
            {{ error }}
            <button type="button" class="btn btn-outline-danger btn-sm ml-2" :disabled="loading || saving" @click="reload">Reload social links</button>
        </div>
        <p v-if="notice" class="ma-error ma-success" role="status">{{ notice }}</p>
    </form>
</template>

<script>
import { request } from './mobileApp';

export default {
    props: { editable: Boolean },
    data() {
        return {
            channels: [
                { key: 'facebook', label: 'Facebook', icon: 'fab fa-facebook', hint: 'Username or Facebook URL' },
                { key: 'instagram', label: 'Instagram', icon: 'fab fa-instagram', hint: 'Username or Instagram URL' },
                { key: 'youtube', label: 'YouTube', icon: 'fab fa-youtube', hint: '@handle or YouTube URL' },
                { key: 'tiktok', label: 'TikTok', hint: '@handle or TikTok URL' },
                { key: 'app_store', label: 'App Store review (iOS)', icon: 'fab fa-app-store-ios', hint: 'App Store ID or listing URL' },
                { key: 'google_play', label: 'Google Play review (Android)', icon: 'fab fa-google-play', hint: 'Package name or Google Play URL' },
            ],
            links: null, revision: '', baseline: '', reason: '', fields: {}, error: '', notice: '',
            loading: false, saving: false, stale: false,
        };
    },
    computed: {
        changed() { return !!this.links && JSON.stringify(this.payload()) !== this.baseline; },
        dirty() { return this.changed || this.reason.length > 0; },
        canSave() { return this.editable && this.changed && this.reason.length >= 3 && !this.loading && !this.saving && !this.stale; },
    },
    mounted() { this.load(); },
    methods: {
        payload() {
            return Object.fromEntries(this.channels.map(({ key }) => [key, {
                enabled: this.links[key].enabled, url: this.links[key].url || null,
            }]));
        },
        apply(data) {
            this.links = data.links;
            this.revision = data.revision;
            this.baseline = JSON.stringify(this.payload());
            this.reason = '';
            this.fields = {};
            this.stale = false;
        },
        async reload() {
            if (this.dirty && !window.confirm('Discard your unsaved social link changes?')) return;
            await this.load();
        },
        async load() {
            if (this.loading || this.saving) return;
            this.loading = true;
            this.error = this.notice = '';
            try { this.apply(await request(this, 'get', 'settings/socials')); }
            catch (error) { this.error = error.message; }
            finally { this.loading = false; }
        },
        async save() {
            if (!this.canSave) return;
            this.saving = true;
            this.error = this.notice = '';
            this.fields = {};
            try {
                this.apply(await request(this, 'put', 'settings/socials', {
                    links: this.payload(), revision: this.revision, reason: this.reason,
                }));
                this.notice = 'Social links saved.';
            } catch (error) {
                this.stale = error.status === 409;
                this.fields = error.fields || {};
                const keys = Object.keys(this.fields);
                if (!keys.length || keys.some(key => !this.channels.some(channel => key === 'links.' + channel.key + '.url'))) {
                    this.error = error.message;
                }
            } finally { this.saving = false; }
        },
    },
};
</script>
