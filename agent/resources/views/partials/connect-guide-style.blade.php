{{-- 共享样式：/agent-connect 与 /admin/agent-guide 的接入内容块共用，保证卡片规格、换行与复制按钮外观一致。 --}}
<style>
    .cmf-connect-content { max-width: 100%; min-width: 0; }
    .cmf-connect-content h1 { color: #111827; font-size: 22px; margin: 0 0 8px; }
    .cmf-connect-content .lead { margin: 0 0 24px; color: #4b5563; font-size: 14px; line-height: 1.6; }
    .cmf-connect-content .card { box-sizing: border-box; max-width: 100%; background: #fff; color: #111827; border: 1px solid #e5e7eb; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,.06); padding: 18px 20px; margin-bottom: 16px; }
    .cmf-connect-content .card h2 { color: #111827; font-size: 15px; margin: 0 0 8px; }
    .cmf-connect-content .card h3 { color: #111827; font-size: 13px; margin: 14px 0 6px; }
    .cmf-connect-content .card p { margin: 0 0 10px; color: #4b5563; font-size: 14px; line-height: 1.6; }
    .cmf-connect-content .card p:last-child { margin-bottom: 0; }
    .cmf-connect-content .card-head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 12px; margin-bottom: 6px; }
    .cmf-connect-content .card-head h2 { margin: 0; }
    .cmf-connect-content .hint { font-size: 13px; }
    .cmf-connect-content code, .cmf-connect-content pre { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; overflow-wrap: anywhere; word-break: break-word; }
    .cmf-connect-content code.url { display: inline-block; background: #eef2ff; color: #3730a3; border-radius: 6px; padding: 4px 8px; font-size: 13px; word-break: break-all; }
    .cmf-connect-content pre { box-sizing: border-box; max-width: 100%; background: #111827; color: #f9fafb; border-radius: 10px; padding: 12px 14px; font-size: 13px; line-height: 1.6; white-space: pre-wrap; word-break: break-word; overflow-wrap: anywhere; margin: 0; }
    .cmf-connect-content .copy { font-size: 13px; padding: 5px 12px; border-radius: 8px; border: 1px solid #d1d5db; background: #fff; color: #374151; cursor: pointer; }
    .cmf-connect-content .copy:hover { background: #f9fafb; }
    .cmf-connect-content .fallback { color: #b45309; font-size: 13px; margin-top: 8px; }
    .cmf-connect-content ul, .cmf-connect-content ol { margin: 0 0 10px; padding-left: 20px; color: #4b5563; font-size: 14px; line-height: 1.7; }
    .cmf-connect-content table { width: 100%; border-collapse: collapse; font-size: 13px; color: #4b5563; }
    .cmf-connect-content th, .cmf-connect-content td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    .cmf-connect-content th { color: #111827; font-weight: 600; }
    .cmf-connect-content footer { margin-top: 24px; color: #9ca3af; font-size: 12px; text-align: center; }
    .cmf-connect-content .notice { border-left: 3px solid #9ca3af; }
    /* 只响应面板的 dark 祖先，不改变公开页的默认浅色外观。 */
    .dark .cmf-connect-content h1 { color: #f9fafb; }
    .dark .cmf-connect-content .card { background: #1f2937; color: #f9fafb; border-color: #4b5563; }
    .dark .cmf-connect-content .card h2,
    .dark .cmf-connect-content .card h3 { color: #f9fafb; }
    .dark .cmf-connect-content .lead,
    .dark .cmf-connect-content .card p,
    .dark .cmf-connect-content ul,
    .dark .cmf-connect-content ol,
    .dark .cmf-connect-content table { color: #d1d5db; }
    .dark .cmf-connect-content th { color: #f9fafb; border-color: #4b5563; }
    .dark .cmf-connect-content td { border-color: #4b5563; }
    .dark .cmf-connect-content code.url { background: #312e81; color: #e0e7ff; }
    .dark .cmf-connect-content .copy { background: #374151; color: #f9fafb; border-color: #6b7280; }
    .dark .cmf-connect-content .copy:hover { background: #4b5563; }
    .dark .cmf-connect-content .card p.fallback { color: #fcd34d; }
</style>
