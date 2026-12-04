// @vitest-environment node
import { describe, expect, it } from 'vitest';
import { checkCompiledOutput } from './check-compiled-output';

const codes = (js: string) =>
    checkCompiledOutput(js).map((problem) => problem.code);

describe('checkCompiledOutput', () => {
    it('accepts named imports of the externals at the top and a default export', () => {
        expect(
            checkCompiledOutput(
                'import{useState as a}from"react";import{jsx as j}from"react/jsx-runtime";function W(){a();return j("div",{})}export{W as default};',
            ),
        ).toEqual([]);
    });

    it.each([
        [
            'an import that is not an external',
            'import{a}from"left-pad";export{a as default};',
            'output-import',
        ],
        [
            'a default import',
            'import React from"react";export{React as default};',
            'output-import',
        ],
        [
            'a namespace import',
            'import*as R from"react";export{R as default};',
            'output-import',
        ],
        [
            'an import after code',
            'const x=1;import{useState}from"react";export{x as default};',
            'output-import',
        ],
        [
            'an import the loader cannot read',
            'import{/* } */useState}from"react";export{useState as default};',
            'output-import',
        ],
        [
            'a dynamic import()',
            'function W(){return import("x")}export{W as default};',
            'output-import',
        ],
        [
            'an import meta-call',
            'function W(){return import.defer("x")}export{W as default};',
            'output-import',
        ],
        [
            'another import meta-call',
            'function W(){return import.source("x")}export{W as default};',
            'output-import',
        ],
        [
            'an import with attributes',
            'import{useState}from"react"with{type:"json"};export{useState as default};',
            'output-import',
        ],
        [
            'a require()',
            'function W(){return require("x")}export{W as default};',
            'output-import',
        ],
        [
            'a re-export',
            'export*from"react";function W(){}export{W as default};',
            'output-import',
        ],
        ['no default export', 'function W(){}export{W};', 'output-export'],
    ])('rejects %s', (_name, js, code) => {
        expect(codes(js)).toContain(code);
    });

    it.each([
        [
            'a member',
            'function W(e){return e.type.render}export{W as default};',
        ],
        [
            'an optional member',
            'function W(e){return e?.$$typeof}export{W as default};',
        ],
        [
            'a literal bracket key',
            'function W(e){return e["constructor"]}export{W as default};',
        ],
        [
            'a template bracket key',
            'function W(e){return e[`__proto__`]}export{W as default};',
        ],
        [
            'a destructured key',
            'function W(e){let{render:r}=e;return r}export{W as default};',
        ],
        [
            'a destructured shorthand',
            'function W({_owner}){return _owner}export{W as default};',
        ],
        [
            'an object key',
            'function W(){return{__proto__:null}}export{W as default};',
        ],
        [
            'a method key',
            'function W(){return{innerHTML(){}}}export{W as default};',
        ],
    ])(
        'names only the properties a widget may read: refuses %s',
        (_name, js) => {
            expect(codes(js)).toContain('output-property');
        },
    );

    it.each([
        [
            'data members',
            'function W(e){return e.type+e.props+e.key+e.amount}export{W as default};',
        ],
        [
            'a key a widget may set',
            'function W(){return{render:1,type:"a"}}export{W as default};',
        ],
        [
            'a forbidden name as plain text',
            'function W(){return"constructor render"}export{W as default};',
        ],
        [
            'a renamed variable',
            'function W(){let constructor=1;return constructor}export{W as default};',
        ],
    ])('keeps %s', (_name, js) => {
        expect(checkCompiledOutput(js)).toEqual([]);
    });

    it.each([
        [
            'an import form it cannot read',
            'import source r from"x";function W(){return null}export{W as default};',
        ],
        ['an unclosed block', 'function W(){return null export{W as default};'],
    ])('reads the whole module or refuses it: %s', (_name, js) => {
        expect(codes(js)).toEqual(['output-syntax']);
    });

    it.each([
        [
            'an assignment pattern',
            'function W(e){let r;({render:r}=e);return r}export{W as default};',
        ],
        [
            'a shorthand pattern',
            'function W(e){let render;({render}=e);return render}export{W as default};',
        ],
        [
            'a nested pattern',
            'function W(e){let r;({a:{render:r}}={a:e});return r}export{W as default};',
        ],
        [
            'a pattern in an array',
            'function W(e){let r;[{render:r}]=[e];return r}export{W as default};',
        ],
        [
            'a for-of head',
            'function W(e){let r;for({render:r}of[e]);return r}export{W as default};',
        ],
        [
            'a for-in head',
            'function W(e){let r;for({render:r}in e);return r}export{W as default};',
        ],
        [
            'a computed key in a pattern',
            'function W(e){let r;({["render"]:r}=e);return r}export{W as default};',
        ],
        [
            'a pattern with a default',
            'function W(e){let r;({render:r=1}=e);return r}export{W as default};',
        ],
    ])('reads through %s with the read rule', (_name, js) => {
        expect(codes(js)).toContain('output-property');
    });

    it.each([
        [
            'a key in a value assigned',
            'function W(){let o;o={render:1};return o}export{W as default};',
        ],
        [
            'a key in a list',
            'function W(){return[{render:1}]}export{W as default};',
        ],
        [
            'a key in a nested value',
            'function W(){return{a:{render:1}}}export{W as default};',
        ],
        [
            'a key in a default value',
            'function W(e){let a;({a={render:1}}=e);return a}export{W as default};',
        ],
    ])('keeps %s', (_name, js) => {
        expect(checkCompiledOutput(js)).toEqual([]);
    });
});
