import Alpine from '@alpinejs/csp/src/index.js';
import { runIfTypeOfFunction, shouldAutoEvaluateFunctions } from 'alpinejs/src/evaluator';
import { injectMagics } from 'alpinejs/src/magics';
import { closestDataStack, mergeProxies } from 'alpinejs/src/scope';
import { handleError, tryCatch } from 'alpinejs/src/utils/error';
import assetUrl from 'virtual:ledgerline-alpine-expressions';

const expressionMap = Symbol.for('ledgerline.alpine.expressions');
const bindings = new WeakMap();

let expressions;

export async function loadViewBindings() {
    await new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = assetUrl;
        script.onload = () => {
            script.remove();
            resolve();
        };
        script.onerror = () => {
            script.remove();
            reject(new Error('Could not load the application view bindings'));
        };
        document.head.append(script);
    });

    expressions = window[expressionMap];
    delete window[expressionMap];
    if (!(expressions instanceof Map)) throw new Error('Application view bindings are incomplete');
}

function dataStack(el) {
    const magics = {};
    injectMagics(magics, el);
    return [magics, ...closestDataStack(el)];
}

function compiled(expression) {
    const runner = expressions.get(expression.trim());
    if (!runner) throw new Error('Unregistered application view binding');
    return runner;
}

Alpine.setEvaluator((el, expression) => {
    const data = dataStack(el);
    const evaluate = (receiver = () => {}, { scope = {}, params = [], context } = {}) => {
        const merged = mergeProxies([scope, ...data]);
        if (typeof expression === 'function') {
            if (!shouldAutoEvaluateFunctions) return receiver(expression);
            return runIfTypeOfFunction(receiver, expression.apply(merged, params), merged, params, el);
        }
        const result = compiled(expression).call(context, merged);
        if (result instanceof Promise) {
            result.then(value => runIfTypeOfFunction(receiver, value, merged, params, el))
                .catch(error => handleError(error, el, expression));
        } else {
            runIfTypeOfFunction(receiver, result, merged, params, el);
        }
    };
    return tryCatch.bind(null, el, expression, evaluate);
});

Alpine.setRawEvaluator((el, expression, { scope = {}, params = [], context } = {}) => {
    const merged = mergeProxies([scope, ...dataStack(el)]);
    const result = compiled(expression).call(context, merged);
    return typeof result === 'function' && shouldAutoEvaluateFunctions ? result.apply(merged, params) : result;
});

Alpine.magic('binding', el => {
    if (!bindings.has(el)) {
        const raw = el.getAttribute('data-alpine-values');
        bindings.set(el, raw ? JSON.parse(raw) : []);
    }
    return bindings.get(el);
});

// Rich text is sanitized by its owning component. Do not initialize any
// Alpine directives within the resulting markup.
Alpine.directive('preview-html', (el, { expression }, { effect, evaluateLater }) => {
    const read = evaluateLater(expression);
    effect(() => read(value => Alpine.mutateDom(() => { el.innerHTML = value ?? ''; })));
});

export default Alpine;
