'use strict';

window.addEventListener('DOMContentLoaded', async function () {
    const operations = document.getElementById('operations');
    const filter = document.getElementById('operation-filter');
    const tokenInput = document.getElementById('bearer-token');
    const tokenStatus = document.getElementById('authorization-status');
    let token = '';
    let spec;

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== undefined) node.textContent = text;
        if (className) node.className = className;
        return node;
    }

    function resolve(value) {
        const seen = new Set();
        while (value && typeof value.$ref === 'string') {
            const ref = value.$ref;
            if (!ref.startsWith('#/') || seen.has(ref)) return value;
            seen.add(ref);
            value = ref.slice(2).split('/').reduce(function (result, key) {
                return result && result[key.replace(/~1/g, '/').replace(/~0/g, '~')];
            }, spec);
        }
        return value || {};
    }

    function example(schema, depth) {
        schema = resolve(schema);
        if (schema.example !== undefined) return schema.example;
        if (schema.default !== undefined) return schema.default;
        if (schema.enum && schema.enum.length) return schema.enum[0];
        if (depth > 8) return null;
        if (schema.type === 'object' || schema.properties) {
            const result = {};
            Object.entries(schema.properties || {}).forEach(function ([key, value]) {
                result[key] = example(value, depth + 1);
            });
            return result;
        }
        if (schema.type === 'array') return [example(schema.items || {}, depth + 1)];
        if (schema.type === 'integer' || schema.type === 'number') return 0;
        if (schema.type === 'boolean') return false;
        return '';
    }

    function addDescription(parent, text) {
        if (text) parent.append(element('p', text, 'description'));
    }

    function renderOperation(path, method, operation) {
        const item = element('details', undefined, 'operation');
        item.dataset.search = (method + ' ' + path + ' ' + (operation.summary || '')).toLowerCase();
        const summary = element('summary', undefined, 'operation-summary');
        summary.append(element('span', method.toUpperCase(), 'method method-' + method));
        summary.append(element('code', path, 'operation-path'));
        summary.append(element('span', operation.summary || '', 'operation-title'));
        if (operation.security && operation.security.length) summary.append(element('span', 'Protected', 'protected'));
        item.append(summary);

        const content = element('div', undefined, 'operation-content');
        addDescription(content, operation.description);
        if (operation['x-required-role']) addDescription(content, 'Required role: ' + operation['x-required-role']);
        const form = element('form');
        const parameters = (operation.parameters || []).map(resolve);
        if (parameters.length) {
            form.append(element('h3', 'Parameters'));
            parameters.forEach(function (parameter, index) {
                const field = element('div', undefined, 'field');
                const id = operation.operationId + '-parameter-' + index;
                const label = element('label', parameter.name + ' · ' + parameter.in + (parameter.required ? ' · required' : ''));
                label.htmlFor = id;
                const schema = resolve(parameter.schema || {});
                let input;
                if (Array.isArray(schema.enum)) {
                    input = element('select');
                    input.append(element('option', 'Select a value'));
                    input.firstChild.value = '';
                    schema.enum.forEach(function (value) {
                        const option = element('option', String(value));
                        option.value = String(value);
                        input.append(option);
                    });
                } else {
                    input = element('input');
                    input.type = 'text';
                }
                input.id = id;
                input.required = Boolean(parameter.required);
                input.dataset.index = String(index);
                if (parameter.example !== undefined) input.value = String(parameter.example);
                else if (schema.default !== undefined) input.value = String(schema.default);
                field.append(label, input);
                addDescription(field, parameter.description);
                if (schema.type) addDescription(field, 'Type: ' + schema.type + (schema.format ? ' (' + schema.format + ')' : ''));
                form.append(field);
            });
        }
        const body = resolve(operation.requestBody);
        const media = body.content && body.content['application/json'];
        let bodyInput;
        if (media) {
            form.append(element('h3', 'Request body'));
            const label = element('label', 'JSON body' + (body.required ? ' · required' : ''));
            bodyInput = element('textarea');
            bodyInput.id = operation.operationId + '-body';
            bodyInput.rows = 7;
            bodyInput.spellcheck = false;
            bodyInput.required = Boolean(body.required);
            label.htmlFor = bodyInput.id;
            const sample = media.example !== undefined ? media.example : example(media.schema || {type: 'object'}, 0);
            bodyInput.value = JSON.stringify(sample, null, 2);
            form.append(label, bodyInput);
            addDescription(form, body.description);
            if (media.schema) {
                const schemaDetails = element('details', undefined, 'schema-details');
                schemaDetails.append(element('summary', 'Request schema'));
                schemaDetails.append(element('pre', JSON.stringify(resolve(media.schema), null, 2)));
                form.append(schemaDetails);
            }
        } else if (body.content) {
            addDescription(form, 'This explorer supports JSON request bodies only.');
        }
        const submit = element('button', 'Send request', 'send-button');
        submit.type = 'submit';
        if (body.content && !media) submit.disabled = true;
        form.append(submit);
        const result = element('div', undefined, 'request-result');
        result.setAttribute('aria-live', 'polite');
        form.append(result);
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            result.replaceChildren();
            try {
                let requestPath = path;
                const query = new URLSearchParams();
                const headers = new Headers({'Accept': 'application/json'});
                parameters.forEach(function (parameter, index) {
                    const input = form.querySelector('[data-index="' + index + '"]');
                    const value = input.value;
                    if (!value && !parameter.required) return;
                    if (parameter.in === 'path') {
                        if (value === '.' || value === '..') throw new Error('Path parameters cannot be . or ...');
                        requestPath = requestPath.replace('{' + parameter.name + '}', encodeURIComponent(value));
                    } else if (parameter.in === 'query') {
                        query.append(parameter.name, value);
                    } else if (parameter.in === 'header') {
                        if (/^(authorization|cookie|host)$/i.test(parameter.name)) throw new Error('This header cannot be set here.');
                        headers.set(parameter.name, value);
                    } else {
                        throw new Error('Unsupported parameter location: ' + parameter.in);
                    }
                });
                if (requestPath.includes('{') || requestPath.includes('}')) throw new Error('Complete all path parameters.');
                const url = new URL(requestPath, window.location.origin);
                if (url.origin !== window.location.origin || !url.pathname.startsWith('/api/')) throw new Error('Only same-origin API requests are allowed.');
                url.search = query.toString();
                const options = {method: method.toUpperCase(), headers: headers, credentials: 'omit', redirect: 'error'};
                if (operation.security && operation.security.length && token) headers.set('Authorization', 'Bearer ' + token);
                if (bodyInput && bodyInput.value.trim()) {
                    const data = JSON.parse(bodyInput.value);
                    if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error('The JSON body must be an object.');
                    headers.set('Content-Type', 'application/json');
                    options.body = bodyInput.value;
                }
                submit.disabled = true;
                result.append(element('p', 'Sending request…'));
                const response = await fetch(url, options);
                const text = await response.text();
                result.replaceChildren(element('h3', 'Response · ' + response.status + ' ' + response.statusText));
                const responseHeaders = Array.from(response.headers.entries()).map(function (entry) { return entry.join(': '); }).join('\n');
                result.append(element('pre', responseHeaders || 'No response headers'));
                let display = text || '(empty body)';
                if (text) {
                    try { display = JSON.stringify(JSON.parse(text), null, 2); } catch (error) { /* Display non-JSON responses as text. */ }
                }
                result.append(element('pre', display));
            } catch (error) {
                result.replaceChildren(element('p', 'Request failed: ' + error.message, 'error'));
            } finally {
                submit.disabled = false;
            }
        });
        content.append(form);
        const responses = element('section', undefined, 'responses');
        responses.append(element('h3', 'Responses'));
        Object.entries(operation.responses || {}).forEach(function ([status, definition]) {
            const response = resolve(definition);
            const row = element('div', undefined, 'response');
            row.append(element('strong', status), element('span', response.description || ''));
            if (response.content) {
                const schema = element('details');
                schema.append(element('summary', 'Response content'));
                schema.append(element('pre', JSON.stringify(response.content, null, 2)));
                row.append(schema);
            }
            responses.append(row);
        });
        content.append(responses);
        item.append(content);
        return item;
    }

    document.getElementById('authorization-form').addEventListener('submit', function (event) {
        event.preventDefault();
        token = tokenInput.value.trim();
        tokenInput.value = '';
        tokenStatus.textContent = token ? 'Token set for this page' : 'Not authorized';
    });
    document.getElementById('clear-token').addEventListener('click', function () {
        token = '';
        tokenInput.value = '';
        tokenStatus.textContent = 'Not authorized';
    });
    filter.addEventListener('input', function () {
        const term = filter.value.trim().toLowerCase();
        let visible = 0;
        Array.from(operations.children).forEach(function (item) {
            item.hidden = !item.dataset.search.includes(term);
            if (!item.hidden) visible++;
        });
        document.getElementById('no-operations').hidden = visible !== 0;
    });

    try {
        const response = await fetch('/api/openapi.json', {credentials: 'omit', redirect: 'error'});
        if (!response.ok) throw new Error('Unable to load the API definition.');
        spec = await response.json();
        if (!spec.paths || typeof spec.paths !== 'object') throw new Error('Invalid API definition.');
        Object.entries(spec.paths).forEach(function ([path, methods]) {
            Object.entries(methods).forEach(function ([method, operation]) {
                if (['get', 'post', 'put', 'patch', 'delete', 'head', 'options'].includes(method)) {
                    operations.append(renderOperation(path, method, operation));
                }
            });
        });
        filter.dispatchEvent(new Event('input'));
    } catch (error) {
        document.getElementById('docs-error').hidden = false;
    } finally {
        document.getElementById('docs-loading').hidden = true;
    }
});
