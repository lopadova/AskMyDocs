// Standalone synthetic component browser smoke test. No Laravel server or DB.
import { createServer } from 'vite';
import react from '@vitejs/plugin-react';
import tailwind from '@tailwindcss/vite';
import { chromium } from 'playwright';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { mkdtemp, writeFile, rm } from 'node:fs/promises';
import assert from 'node:assert/strict';
import os from 'node:os';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const fixture = await mkdtemp(path.join(root, '.qa-progressive-review-'));
const directory = path.basename(fixture);
const cache = await mkdtemp(path.join(os.tmpdir(), 'askmydocs-progressive-vite-'));
const port = 19137;
let server;
let browser;
try {
    await writeFile(path.join(fixture, 'index.html'), '<html lang="it"><head><meta charset="utf-8"><title>Synthetic chat QA</title></head><body><div id="root"></div><script type="module" src="./fixture.tsx"></script></body></html>');
    await writeFile(path.join(fixture, 'fixture.tsx'), `
import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MessageThread } from '../frontend/src/features/chat/MessageThread';
import '../frontend/src/styles/globals.css';
import '../frontend/src/features/chat/agent-research-timeline.css';
const client = new QueryClient({defaultOptions:{queries:{retry:false}}});
const base = {run_id:'qa-run',phase:'research',locale:'it-IT',message_key:null,message_params:{},message:null,progress:null,can_cancel:true,created_at:null,conversation_id:42};
const first = {...base,sequence:1,type:'tool.started',data:{tool_kind:'api',execution_id:1,tool_display_name:'ERP'}};
const second = {...base,sequence:2,type:'tool.started',data:{tool_kind:'knowledge',execution_id:2,tool_display_name:'KB',purpose:'Ordine 123'}};
const third = {...base,sequence:3,type:'tool.started',data:{tool_kind:'knowledge',execution_id:3,tool_display_name:'KB',purpose:'Ordine 456'}};
const result = {...base,sequence:4,type:'research.result',data:{execution_id:1,records:[{id:'A-101',status:'Shipped'}],summaries:['Il sistema registra l’ordine come spedito.']}};
const synthesis = {...base,sequence:5,type:'synthesis.started',data:{}};
const finalEvent = {...base,sequence:6,type:'run.completed',data:{}};
const msg = (id:number,role:'user'|'assistant',content:string,metadata:any) => ({id,role,content,metadata,rating:null,created_at:'2026-12-11T12:00:00Z'});
function Fixture(){
 const [phase,setPhase]=useState(0);
 const question=msg(10,'user','Qual è lo stato del mio ordine?',{agent_run_id:'qa-run'});
 const interim=msg(11,'assistant','Il sistema registra l’ordine come spedito.',{agent_run_id:'qa-run',session_interim:true,reply_to_user_message_id:10});
 const final=msg(12,'assistant','L’ordine A-101 è spedito; verifica il tracking.',{agent_run_id:'qa-run',reply_to_user_message_id:10});
 const events=[first,second,third,...phase>=1?[result]:[],...phase>=2?[synthesis]:[],...phase>=3?[finalEvent]:[]];
 return <><button id="next" onClick={()=>setPhase(p=>p+1)}>Avanza fixture</button><div style={{height:600,width:800}}><MessageThread conversationId={42} messages={[question,...phase>=1?[interim]:[],...phase>=3?[final]:[]]} sdkStatus={phase>=3?'ready':'streaming'} activeAgentRunId={phase>=3?null:'qa-run'} agentEvents={events}/></div></>;
}
createRoot(document.getElementById('root')!).render(<QueryClientProvider client={client}><Fixture/></QueryClientProvider>);
`);
    server = await createServer({
        root, configFile: false, plugins: [react(), tailwind()],
        resolve: { alias: { '@': path.join(root, 'frontend/src') } },
        cacheDir: cache, server: { host: '127.0.0.1', port, strictPort: true },
    });
    await server.listen();
    browser = await chromium.launch({ headless: true });
    const page = await browser.newPage();
    await page.route('**/*', route => new URL(route.request().url()).origin === `http://127.0.0.1:${port}` ? route.continue() : route.abort());
    await page.goto(`http://127.0.0.1:${port}/${directory}/index.html`);
    const panel = page.getByRole('button', { name: 'Avanzamento e fonti · non è la risposta finale' });
    await panel.waitFor();
    assert.equal(await panel.getAttribute('aria-expanded'), 'true');
    assert.match(await page.getByRole('status').innerText(), /3 ricerche in parallelo/);
    await page.locator('#next').click();
    await page.getByTestId('chat-message-11').getByText('Il sistema registra l’ordine come spedito.', { exact: true }).waitFor();
    await page.getByRole('button', { name: 'Riassunto verificato' }).click();
    await page.getByRole('dialog', { name: 'Evidenza preliminare verificata' }).getByText('Il sistema registra l’ordine come spedito.', { exact: true }).waitFor();
    await page.keyboard.press('Escape');
    await page.locator('#next').click();
    await page.getByText('Sto organizzando le idee…', { exact: true }).waitFor();
    await page.locator('#next').click();
    await page.getByText('L’ordine A-101 è spedito; verifica il tracking.', { exact: true }).waitFor();
    await page.waitForFunction(() => [...document.querySelectorAll('[aria-expanded="false"]')].some(element => element.textContent?.includes('Avanzamento e fonti')));
    assert.equal(await panel.getAttribute('aria-expanded'), 'false');
    await panel.click();
    assert.equal(await panel.getAttribute('aria-expanded'), 'true');
    console.log('PASS Chromium: parallel status, interim message, verified summary popover, synthesis banner, collapse/reopen.');
} finally {
    await browser?.close();
    await server?.close();
    await rm(fixture, { recursive: true, force: true });
    await rm(cache, { recursive: true, force: true });
}
