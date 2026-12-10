<template>
    <form class="ma-form" @submit.prevent="save">
        <fieldset :disabled="busy || stale || !editable">
            <legend>{{ name }} updates</legend>
            <p v-if="loading" role="status">Loading release settings…</p>
            <template v-if="policy">
                <p v-if="inherited" class="ma-muted">This platform uses the shared release settings. The first save replaces them for {{ name }}. Check any version or store link configured on the mobile server before saving.</p>
                <div class="ma-grid">
                    <div v-for="field in versionFields" :key="field.key" class="ma-field">
                        <label :for="id(field.key)">{{ field.label }}</label>
                        <input :id="id(field.key)" v-model.trim="policy[field.key]" class="form-control" required maxlength="30" placeholder="1.0.0"
                            :aria-invalid="!!fields['policy.' + field.key]" :aria-describedby="fields['policy.' + field.key] ? id(field.key + '-error') : null">
                        <small v-if="fields['policy.' + field.key]" :id="id(field.key + '-error')" class="text-danger" role="alert">{{ fields['policy.' + field.key][0] }}</small>
                    </div>
                    <div class="ma-field">
                        <label :for="id('url')">{{ store }} URL</label>
                        <input :id="id('url')" v-model.trim="policy.store_url" class="form-control" type="url" maxlength="255" :required="policy.force_update"
                            :placeholder="platform === 'android' ? 'https://play.google.com/…' : 'https://apps.apple.com/…'"
                            :aria-invalid="!!fields['policy.store_url']" :aria-describedby="fields['policy.store_url'] ? id('url-error') : null">
                        <small v-if="fields['policy.store_url']" :id="id('url-error')" class="text-danger" role="alert">{{ fields['policy.store_url'][0] }}</small>
                    </div>
                </div>
                <label class="ma-check mt-3">
                    <input type="checkbox" v-model="policy.force_update">
                    <span>Require latest {{ name }} version<small>Versions below the minimum always require an update. Turning this on also blocks versions below the latest.</small></span>
                </label>
                <template v-if="editable">
                    <div class="ma-field mt-3 mb-3">
                        <label :for="id('reason')">Reason for this {{ name }} change</label>
                        <input :id="id('reason')" v-model.trim="reason" class="form-control" required minlength="3" maxlength="1000"
                            :aria-invalid="!!fields.reason" :aria-describedby="fields.reason ? id('reason-error') : null">
                        <small v-if="fields.reason" :id="id('reason-error')" class="text-danger" role="alert">{{ fields.reason[0] }}</small>
                    </div>
                    <button class="btn btn-success" :disabled="!canSave">{{ saving ? 'Saving…' : 'Save ' + name + ' policy' }}</button>
                </template>
            </template>
        </fieldset>
        <div v-if="error" class="ma-error" role="alert">
            {{ error }} <button type="button" class="btn btn-outline-danger btn-sm ml-2" :disabled="busy" @click="reload">Reload {{ name }} policy</button>
        </div>
        <p v-if="notice" class="ma-error ma-success" role="status">{{ notice }}</p>
    </form>
</template>

<script>
import { request } from './mobileApp';

export default {
    props: { platform: { type: String, required: true }, editable: Boolean },
    data() {
        return {
            versionFields: [
                { key: 'latest_version', label: 'Latest app version' },
                { key: 'minimum_supported_version', label: 'Minimum supported version' },
            ],
            policy: null, revision: '', baseline: '', inherited: false, reason: '',
            loading: false, saving: false, stale: false, error: '', fields: {}, notice: '',
        };
    },
    computed: {
        name() { return this.platform === 'android' ? 'Android' : 'iOS'; },
        store() { return this.platform === 'android' ? 'Google Play' : 'App Store'; },
        endpoint() { return 'settings/releases/' + this.platform; },
        busy() { return this.loading || this.saving; },
        changed() { return !!this.policy && JSON.stringify(this.payload()) !== this.baseline; },
        dirty() { return this.changed || this.reason.length > 0; },
        canSave() {
            return this.editable && !!this.policy && !this.busy && !this.stale &&
                (this.changed || this.inherited) && this.reason.length >= 3;
        },
    },
    mounted() { this.load(); },
    methods: {
        id(field) { return 'ma-release-' + this.platform + '-' + field; },
        payload() { return { ...this.policy, store_url: this.policy.store_url || null }; },
        apply(data) {
            this.policy = { ...data.policy };
            this.revision = data.revision;
            this.inherited = data.inherited;
            this.baseline = JSON.stringify(this.payload());
            this.reason = '';
            this.stale = false;
            this.fields = {};
        },
        async reload() {
            if (this.dirty && !window.confirm('Discard your unsaved ' + this.name + ' policy edits?')) return;
            await this.load();
        },
        async load() {
            if (this.busy) return;
            this.loading = true;
            this.error = this.notice = '';
            try { this.apply(await request(this, 'get', this.endpoint)); }
            catch (error) { this.error = error.message; }
            finally { this.loading = false; }
        },
        async save() {
            if (!this.canSave) return;
            this.saving = true;
            this.error = this.notice = '';
            this.fields = {};
            try {
                const data = await request(this, 'put', this.endpoint, { policy: this.payload(), revision: this.revision, reason: this.reason });
                this.apply(data);
                this.notice = this.name + ' release policy saved.';
            } catch (error) {
                this.stale = error.status === 409;
                this.fields = error.fields || {};
                const inline = ['policy.latest_version', 'policy.minimum_supported_version', 'policy.store_url', 'reason'];
                const keys = Object.keys(this.fields);
                if (!keys.length || keys.some(key => !inline.includes(key))) this.error = error.message;
            } finally { this.saving = false; }
        },
    },
};
</script>
