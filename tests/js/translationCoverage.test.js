import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';

function filesUnder(dir, extension = /\.(vue|js)$/) {
    return readdirSync(dir, { withFileTypes: true }).flatMap((item) => {
        const path = join(dir, item.name);
        return item.isDirectory() ? filesUnder(path, extension) : extension.test(path) ? [path] : [];
    });
}

test('every literal frontend translation key exists in Vietnamese and English', () => {
    const used = new Set();
    for (const file of filesUnder('resources/js')) {
        const content = readFileSync(file, 'utf8');
        for (const match of content.matchAll(/\bt\(\s*['"]([\w.]+)['"]\s*[,)]/g)) used.add(match[1]);
        for (const match of content.matchAll(/\b(?:labelKey|titleKey|descriptionKey|subtitleKey)\s*:\s*['"]([\w.]+)['"]/g)) used.add(match[1]);
    }
    for (const locale of ['vi', 'en']) {
        const source = readFileSync(`resources/lang/${locale}/lang.php`, 'utf8');
        const available = new Set([...source.matchAll(/^\s*'([^']+)'\s*=>/gm)].map((match) => match[1]));
        const missing = [...used].filter((key) => !available.has(key)).sort();
        assert.deepEqual(missing, [], `${locale} is missing: ${missing.join(', ')}`);
    }
});

test('every literal backend lang key exists in Vietnamese and English', () => {
    const used = new Set();
    for (const file of filesUnder('app', /\.php$/)) {
        const content = readFileSync(file, 'utf8');
        for (const match of content.matchAll(/__\(\s*['"]lang\.([\w.]+)['"]/g)) used.add(match[1]);
    }
    for (const locale of ['vi', 'en']) {
        const source = readFileSync(`resources/lang/${locale}/lang.php`, 'utf8');
        const available = new Set([...source.matchAll(/^\s*'([^']+)'\s*=>/gm)].map((match) => match[1]));
        const missing = [...used].filter((key) => !available.has(key)).sort();
        assert.deepEqual(missing, [], `${locale} is missing: ${missing.join(', ')}`);
    }
});

test('dynamic transaction, split and membership statuses have translations in both languages', () => {
    const statuses = ['active', 'inactive', 'removed', 'pending', 'upcoming', 'settled', 'cancelled',
        'included', 'waived', 'voided', 'open', 'partial', 'paid', 'overdue', 'pending_confirmation',
        'confirmed', 'rejected', 'accepted', 'declined', 'revoked', 'expired', 'paused', 'completed', 'archived'];
    for (const locale of ['vi', 'en']) {
        const source = readFileSync(`resources/lang/${locale}/lang.php`, 'utf8');
        for (const status of statuses) assert.ok(new RegExp(`'status_${status}'\\s*=>`).test(source), `${locale}: ${status}`);
    }
});

test('transaction and calendar fallbacks use the agreed Vietnamese planned terminology', () => {
    const affected = filesUnder('resources/js').flatMap((file) => {
        const content = readFileSync(file, 'utf8');
        return content.split(/\r?\n/).filter((line) => /sắp tới/i.test(line) && /upcoming|khoản/i.test(line)).map((line) => `${file}: ${line.trim()}`);
    });
    assert.deepEqual(affected, []);
});

test('every roll-up resolution shown to users has both translations', () => {
    for (const locale of ['vi', 'en']) {
        const source = readFileSync(`resources/lang/${locale}/lang.php`, 'utf8');
        for (const resolution of ['direct', 'mapping', 'override', 'unmapped']) {
            assert.match(source, new RegExp(`'rollup_resolution_${resolution}'\\s*=>`), `${locale}: ${resolution}`);
        }
    }
});

test('admin inventory scope types and audit activities have translations in both languages', () => {
    const types = ['personal', 'team', 'project', 'organization'];
    const actions = ['organization_archived', 'organization_restored', 'organization_renamed', 'role_created', 'role_updated', 'role_deleted',
        'member_role_changed', 'member_removed', 'invitation_issued', 'invitation_accepted', 'invitation_revoked', 'invitation_resent', 'invitation_declined'];
    for (const locale of ['vi', 'en']) {
        const source = readFileSync(`resources/lang/${locale}/lang.php`, 'utf8');
        for (const type of types) assert.ok(source.includes(`'admin_scope_type_${type}' =>`), `${locale}: ${type}`);
        for (const action of actions) assert.ok(source.includes(`'admin_audit_action_${action}' =>`), `${locale}: ${action}`);
    }
});

test('Vietnamese workspace and report labels do not contain untranslated terms', () => {
    const source = readFileSync('resources/lang/vi/lang.php', 'utf8');
    const untranslated = /\b(?:Organizations|Projects|cashbook|mappings|child scopes|Team|override|snapshot|batch)\b/i;
    const affected = source.split(/\r?\n/).filter((line) => /^\s*'[^']+'\s*=>/.test(line) && untranslated.test(line.split('=>').slice(1).join('=>').replace(/:[a-z_]+/gi, '')));
    assert.deepEqual(affected, []);
});

test('category report translates the direct organization badge', () => {
    const report = readFileSync('resources/js/Pages/Reports/Categories.vue', 'utf8');
    assert.doesNotMatch(report, />\s*Global\s*<\/StatusBadge>/);
});

test('Vietnamese workspace terminology distinguishes general and named scopes', () => {
    const source = readFileSync('resources/lang/vi/lang.php', 'utf8');
    const expected = {
        current_workspace: 'Vùng làm việc hiện tại',
        team_workspace: 'Vùng đội nhóm',
        project_workspace: 'Vùng dự án',
        organization_workspace: 'Vùng tổ chức',
        change_workspace: 'Chuyển vùng làm việc',
        personal_workspace_context: 'Vùng cá nhân của bạn',
    };
    for (const [key, value] of Object.entries(expected)) {
        assert.ok(source.includes(`'${key}' => '${value}'`), `${key}: expected ${value}`);
    }
    assert.doesNotMatch(source, /không gian (?:làm việc|cá nhân|dự án)/i);
    assert.match(readFileSync('resources/lang/vi/mail.php', 'utf8'), /'workspace'\s*=>\s*'Vùng làm việc'/);
    assert.doesNotMatch(readFileSync('resources/js/Pages/Errors/HttpError.vue', 'utf8'), /không gian làm việc/i);
});

test('project CSV instructions require the local category column', () => {
    for (const locale of ['vi', 'en']) {
        const source = readFileSync(`resources/lang/${locale}/lang.php`, 'utf8');
        const line = source.split(/\r?\n/).find((entry) => entry.includes("'project_csv_import_help'"));
        assert.match(line, /\bsub_category_id\b/);
        assert.doesNotMatch(line, /(?:global|project)_sub_category_id/);
    }
});
