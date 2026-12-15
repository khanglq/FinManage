import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import * as vue from 'vue';

function loadComponent(translations) {
    const source = readFileSync('resources/js/Components/Form/AppFileInput.vue', 'utf8');
    const descriptor = parse(source).descriptor;
    let code = compileScript(descriptor, { id: 'file-input-test', inlineTemplate: true }).content;
    code = code.replace(/import \{([^}]+)\} from ["']vue["'];?/g,
        (_, names) => `const { ${names.replace(/\s+as\s+/g, ': ')} } = vue;`);
    code = code.replace(/import \{ useI18nText \} from ['"]\.\.\/\.\.\/i18n['"];?/, '');
    code = code.replace('export default', 'return');
    return new Function('vue', 'useI18nText', code)(vue, () => ({ t: (key, fallback) => translations[key] || fallback }));
}

const renderer = vue.createRenderer({
    createElement: type => ({ type, props: {}, children: [], parent: null, text: '' }),
    createText: text => ({ type: '#text', text }),
    createComment: text => ({ type: '#comment', text }),
    setText: (node, text) => { node.text = text; },
    setElementText: (node, text) => { node.text = text; },
    insert: (node, parent) => { node.parent = parent; parent.children.push(node); },
    remove: () => {},
    parentNode: node => node.parent,
    nextSibling: () => null,
    patchProp: (node, key, oldValue, value) => { node.props[key] = value; },
});

test('file picker keeps the file event, language, filename, and reset behavior', async () => {
    for (const [choose, empty] of [['Chọn tệp', 'Chưa chọn tệp'], ['Choose file', 'No file selected']]) {
        const component = loadComponent({ choose_file: choose, no_file_chosen: empty });
        const received = [];
        const root = { children: [] };
        const app = renderer.createApp(component, {
            id: 'receipt', accept: '.pdf', onInput: event => received.push(['input', event.target.files[0]]),
            onChange: event => received.push(['change', event.target.files[0]]),
        });
        const instance = app.mount(root);
        const [input, label, name] = root.children[0].children;
        assert.equal(input.props.id, 'receipt');
        assert.equal(input.props.accept, '.pdf');
        assert.equal(label.text, choose);
        assert.equal(name.text, empty);
        const file = { name: 'sample.pdf' };
        input.files = [file];
        input.value = 'sample.pdf';
        input.props.onInput({ target: input });
        input.props.onChange({ target: input });
        await vue.nextTick();
        assert.equal(name.text, 'sample.pdf');
        assert.deepEqual(received, [['input', file], ['change', file]]);
        instance.clear();
        await vue.nextTick();
        assert.equal(input.value, '');
        assert.equal(name.text, empty);
    }
});
