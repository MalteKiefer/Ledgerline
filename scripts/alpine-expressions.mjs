import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { Script } from 'node:vm';

const expressionsId = 'virtual:ledgerline-alpine-expressions';
const assetName = 'alpine-expressions.js';
const runtimeSymbol = 'ledgerline.alpine.expressions';
const binding = /\s((?:x-[a-z][\w:-]*|@[@]?[a-z][\w.:-]*|::?[\w.:-]+)(?:\.[\w.-]+)?)\s*=\s*(["'])(.*?)\2/gs;
const tag = /<([a-z][\w.:-]*)(?=[\s/>])/gi;
const entities = { amp: '&', apos: "'", gt: '>', lt: '<', quot: '"', nbsp: '\u00a0' };
const nonExpressions = /^(?:x-cloak|x-id-placeholder|x-ignore|x-ref(?:\.|$)|x-teleport(?:\.|$)|x-transition:)/;
const dynamicBlade = /\{\{(?:!|\{)?|\{!!|@(?:js|php|if|foreach|endif)\b/;

function decode(value) {
    return value.replace(/&(?:#(\d+)|#x([\da-f]+)|([a-z]+));/gi, (whole, decimal, hex, name) => {
        if (name) return entities[name] ?? whole;
        const code = decimal ? Number(decimal) : Number.parseInt(hex, 16);
        return code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : '\ufffd';
    });
}

const componentProps = {
    dialog: ['show', 'close'],
    sheet: ['store'],
    'vault-state': ['retry'],
    'search-field': ['busy'],
    'share-recipient': ['dialog', 'lookup'],
    'list-empty': ['filtered'],
    'tag-field': ['after'],
};
const componentDefaults = {
    'share-recipient': { dialog: 'shareDialog', lookup: 'lookUpRecipient()' },
};
const includeProps = {
    'invoices._cat_autocomplete': ['model', 'commit'],
    'invoices._cat_badge': ['name'],
    'invoices._cat_badges': ['list'],
    'invoices._cat_multiselect': ['model', 'commit'],
    'invoices._pagination': ['page', 'perPage', 'pageCount', 'goto', 'setPerPage'],
    'invoices._payment_icon': ['expr'],
};

function collectSources(path, files) {
    for (const entry of readdirSync(path, { withFileTypes: true }).sort((a, b) => a.name > b.name ? 1 : -1)) {
        const name = join(path, entry.name);
        if (entry.isDirectory()) collectSources(name, files);
        else if (entry.name.endsWith('.blade.php')) {
            files.set(name, readFileSync(name, 'utf8').replace(/\{\{--.*?--\}\}|<!--.*?-->/gs, ''));
        }
    }
}

function collectVariants(files) {
    const variants = new Map();
    function add(view, values) {
        if (!variants.has(view)) variants.set(view, []);
        variants.get(view).push(values);
    }
    const openingComponent = /<x-([\w-]+)((?:[^"'<>]|"[^"]*"|'[^']*')*)>/gs;
    const include = /@include\(\s*'([^']+)'\s*,\s*\[((?:[^\]'"]|'[^']*'|"[^"]*")*)\]\)/gs;
    for (const content of files.values()) {
        for (const [, component, attributes] of content.matchAll(openingComponent)) {
            const props = componentProps[component];
            if (!props) continue;
            const values = { ...componentDefaults[component] };
            for (const prop of props) {
                const name = prop === 'after' ? 'commit' : prop;
                const propAttribute = new RegExp(`(?:^|\\s)(:?)(${name})\\s*=\\s*(["'])(.*?)\\3`, 's');
                const match = attributes.match(propAttribute);
                if (match?.[1] || dynamicBlade.test(match?.[4] ?? '')) {
                    throw new Error(`The ${component} ${name} binding must use a static expression`);
                }
                if (match) values[prop] = prop === 'after' && match[4] ? '; ' + match[4] : match[4];
                else values[prop] ??= '';
            }
            if (component !== 'search-field' || values.busy) add(`resources/views/components/${component}.blade.php`, values);
        }
        for (const [, name, attributes] of content.matchAll(include)) {
            const props = includeProps[name];
            if (!props) continue;
            const values = {};
            for (const prop of props) {
                const text = attributes.match(new RegExp(`'${prop}'\\s*=>\\s*'([^']*)'`))?.[1];
                if (text !== undefined) values[prop] = text;
            }
            add('resources/views/' + name.replace('.', '/') + '.blade.php', values);
        }
    }
    // These are the two fixed job tables in the shared upload-tray component.
    // These variants are source expressions, never record names or server data.
    for (const [gallery, jobs] of [
        [true, [['progress.active', 'progress'], ['peopleScanning', 'peopleProgress'], ['dupScanning', 'dupProgress']]],
        [false, [['extractProgress', 'extractProgress'], ['dl.active', null]]],
    ]) {
        for (const [active, job] of [['uploads.length', 'uploads'], ...jobs]) {
            add('resources/views/components/upload-tray.blade.php', {
                busy: jobs.map(([expression]) => expression).join(' || '),
                "gallery ? '|| failedCount' : ''": gallery ? '|| failedCount' : '',
                active, done: job === 'uploads' ? 'uploadsDone' : job ? job + '.done' : '',
                total: job === 'uploads' ? 'uploads.length' : job ? job + '.total' : '',
            });
        }
    }
    return variants;
}

function collectViews(registry) {
    const files = new Map();
    collectSources('resources/views', files);
    const variants = collectVariants(files);
    for (const [name, content] of files) {
        if (/^resources\/views\/(?:auth|public)\//.test(name)) continue;
        const starts = [...content.matchAll(tag)];
        let current = 0;
        for (const match of content.matchAll(binding)) {
            const [, attribute, , encoded] = match;
            while (starts[current + 1]?.index < match.index) current++;
            if (attribute[0] === ':' && !attribute.startsWith('::') && starts[current]?.[1].startsWith('x-')) continue;
            if (nonExpressions.test(attribute)) continue;
            let source = decode(encoded).trim();
            if (!source) continue;
            if (attribute === 'x-for') source = source.match(/^.*?\s+(?:in|of)\s+(.*)$/s)?.[1];
            if (!source) continue;
            const register = code => {
                if (!code) return;
                registry.set(code, name);
                if (/^x-model(?:able)?(?:\.|$)/.test(attribute)) registry.set(code + ' = __placeholder', name);
            };
            if (!dynamicBlade.test(source)) {
                register(source);
                continue;
            }
            if (!variants.has(name)) throw new Error(`Move Blade values out of the Alpine expression in ${name}: ${source}`);
            for (const args of variants.get(name)) {
                if ('total' in args && !args.total && /\{\{ \$(?:total|done) \}\}/.test(source)) continue;
                let missing = false;
                const code = source.replace(/\{\{\s*\$([^}]+?)\s*\}\}/g, (_whole, variable) => {
                    if (!Object.hasOwn(args, variable)) missing = true;
                    return args[variable] ?? '';
                }).trim();
                if (missing || dynamicBlade.test(code)) {
                    throw new Error(`Unregistered Blade component argument in ${name}: ${source}`);
                }
                register(code);
            }
        }
    }
}

function compile(source, name) {
    const statements = /^(?:if\s*\(|(?:const|let)\s)/.test(source);
    // Alpine records the first expression's value, then executes any remaining
    // statements. The classic script preserves its existing scope semantics.
    for (const async of [false, true]) {
        const prefix = async ? 'async ' : '';
        const expression = statements ? `(${prefix}()=>{ ${source}\n })()` : source;
        const body = `${prefix}function (__llScope) { let __llResult; with (__llScope) { __llResult = ${expression}\n }; return __llResult; }`;
        try {
            new Script('(' + body + ')', { filename: name });
            return body;
        } catch (error) {
            if (async) throw new Error(`Invalid Alpine expression in ${name}: ${source}`, { cause: error });
        }
    }
}

function buildScript() {
    const registry = new Map([['{}', assetName], ['index', assetName]]);
    collectViews(registry);
    const entries = [...registry.entries()].map(([source, name]) =>
        `[${JSON.stringify(source)},${compile(source, name)}]`,
    );
    return `globalThis[Symbol.for(${JSON.stringify(runtimeSymbol)})] = new Map([\n${entries.join(',\n')}\n]);\n`;
}

export default function alpineExpressions() {
    const resolvedId = '\0' + expressionsId;
    let production;
    return {
        name: 'ledgerline-alpine-expressions',
        configResolved(config) {
            production = config.command === 'build';
        },
        resolveId(id) {
            if (id === expressionsId) return resolvedId;
        },
        load(id) {
            if (id !== resolvedId) return;
            if (!production) return `export default new URL(${JSON.stringify('/@ledgerline/' + assetName)}, import.meta.url).href;`;
            const reference = this.emitFile({ type: 'asset', name: assetName, source: buildScript() });
            return `export default import.meta.ROLLUP_FILE_URL_${reference};`;
        },
        configureServer(server) {
            server.middlewares.use('/@ledgerline/' + assetName, (_request, response) => {
                response.setHeader('Content-Type', 'text/javascript; charset=utf-8');
                response.setHeader('Cache-Control', 'no-store');
                response.end(buildScript());
            });
        },
    };
}
