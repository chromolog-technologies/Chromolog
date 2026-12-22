import { useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, Check, Copy, Download, ExternalLink, MessageSquare, XCircle } from "lucide-react";
import { API, api, downloadFile, openFile } from "../../lib/api";
import { date, dateTime } from "../../lib/format";
import { useApi, useAction, useToast, Async, PageHeader, Card, Badge, Button, Tabs, Modal, Confirm, Textarea } from "../../components/ui";
import { STATUS_TEXT, isWaiting, mediaUrl } from "./status";

function Media({ name, post }) {
  // The code changes with every new version, so an old picture is never shown for a new post.
  const src = (file) => `${API}/${mediaUrl(name, post, file)}?v=${post.code}`;
  if (!post.files.length) {
    return <p className="rounded-lg bg-slate-50 p-6 text-center text-sm text-slate-500">The files are removed from the website after posting or cancelling.</p>;
  }
  if (post.kind === "reel") {
    return <video key={src(post.files[0])} controls playsInline preload="metadata" poster={post.cover ? src(post.cover) : undefined} src={src(post.files[0])} className="mx-auto max-h-[70vh] w-full max-w-sm rounded-lg bg-black" />;
  }
  if (post.kind === "document") {
    return <Button variant="secondary" icon={ExternalLink} onClick={() => openFile(mediaUrl(name, post, post.files[0]))}>Open the PDF</Button>;
  }
  return (
    <div className="flex snap-x items-start gap-3 overflow-x-auto pb-2">
      {post.files.map((file, i) => (
        <img key={file} src={src(file)} alt={`Slide ${i + 1} of ${post.files.length}`} className={`snap-center rounded-lg border border-slate-200 ${post.files.length > 1 ? "w-64 shrink-0 sm:w-72" : "w-full max-w-md"}`} />
      ))}
    </div>
  );
}

function PagePost({ name, post, onCancel, run, busy }) {
  const toast = useToast();
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(post.caption);
      toast("Caption copied");
    } catch {
      toast("Could not copy. Select the text and copy it.", "error");
    }
  };
  const download = () => run(async () => {
    for (const file of post.files) await downloadFile(mediaUrl(name, post, file), `${name}-${file}`);
  });
  const canCancel = isWaiting(post) || post.status === "scheduled";
  return (
    <div className="grid gap-6 lg:grid-cols-2">
      <Media name={name} post={post} />
      <div className="space-y-4 text-sm">
        <div className="flex flex-wrap items-center gap-2">
          <Badge status={post.status}>{STATUS_TEXT[post.status] || post.status}</Badge>
          <span className="text-slate-600">{post.posted_at ? `Posted ${dateTime(post.posted_at)}` : `Planned for ${dateTime(post.due_at)}`}</span>
          {post.permalink && (
            <a href={post.permalink} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-brand-700 hover:underline">
              Open post <ExternalLink className="h-3.5 w-3.5" />
            </a>
          )}
        </div>
        {isWaiting(post) && !post.connected && <p className="text-amber-700">{post.name} is not connected, so you post this one by hand after approving.</p>}
        {isWaiting(post) && post.connected && post.past && <p className="text-amber-700">The planned time has passed.</p>}
        {post.error && <p className="text-red-700">{post.error}</p>}
        {post.unsure && <p className="text-red-700">It may or may not be on the page. Look at the page before posting it again.</p>}
        <div>
          <div className="mb-1 text-xs font-medium text-slate-500">Caption</div>
          <p className="whitespace-pre-wrap break-words rounded-lg bg-slate-50 p-4 text-slate-800">{post.caption}</p>
          {post.topic && <p className="mt-2 text-slate-500">Topic: {post.topic}</p>}
        </div>
        {post.kind === "reel" && post.page !== "linkedin" && <p className="text-slate-500">AI-generated label: {post.ai ? "shown" : "not shown (real footage)"}</p>}
        {post.approved_by && <p className="text-slate-500">Approved by {post.approved_by}</p>}
        <div className="flex flex-wrap gap-2">
          <Button size="sm" variant="secondary" icon={Copy} onClick={copy}>Copy caption</Button>
          {post.files.length > 0 && <Button size="sm" variant="secondary" icon={Download} onClick={download} busy={busy}>Download files</Button>}
          {canCancel && <Button size="sm" variant="secondary" icon={XCircle} onClick={() => onCancel(post)}>{isWaiting(post) ? `Skip ${post.name}` : `Cancel on ${post.name}`}</Button>}
        </div>
      </div>
    </div>
  );
}

function Detail({ d, reload }) {
  const { post: item } = d;
  const toast = useToast();
  const [run, busy] = useAction();
  const [tab, setTab] = useState(item.posts[0].page);
  const [dialog, setDialog] = useState(null); // "approve" | "changes" | the post to cancel
  const [late, setLate] = useState(false);
  const [note, setNote] = useState("");
  const close = () => setDialog(null);

  const waiting = item.posts.filter(isWaiting);
  const auto = waiting.filter((p) => p.connected);
  const past = auto.filter((p) => p.past);
  const asked = waiting.find((p) => p.note);
  const current = item.posts.find((p) => p.page === tab) || item.posts[0];

  const send = (action, body, done) => run(async () => {
    try {
      const r = await api(`social/posts/${item.package}/${action}`, { method: "POST", body });
      done(r);
    } finally {
      close();
      reload();
    }
  });
  const approve = () => send("approve", { code: item.code, late }, (r) => {
    const lines = Object.entries(r.results).map(([page, what]) => `${page}: ${what}`);
    toast(lines.join(". "), lines.some((l) => l.includes("not scheduled")) ? "error" : "success");
  });
  const askChanges = () => send("changes", { note }, () => {
    setNote("");
    toast("Saved. The new version will need your approval again.");
  });
  const cancel = () => send("cancel", { page: dialog.page }, () => toast(`${dialog.name}: cancelled`));

  return (
    <>
      <PageHeader
        title={item.title || item.package}
        subtitle={date(item.date)}
        actions={waiting.length > 0 && (
          <>
            <Button variant="secondary" icon={MessageSquare} onClick={() => setDialog("changes")}>Ask for changes</Button>
            <Button icon={Check} onClick={() => { setLate(false); setDialog("approve"); }} disabled={!item.code}>Approve</Button>
          </>
        )}
      />
      {waiting.length > 0 && !item.code && <p className="mb-4 rounded-lg bg-amber-50 p-4 text-sm text-amber-800">A new version is being sent. Reload this page in a minute.</p>}
      {asked && (
        <div className="mb-4 rounded-lg bg-brand-50 p-4 text-sm text-brand-700">
          <p className="font-medium">You asked for changes</p>
          <p className="mt-1 whitespace-pre-wrap">{asked.note}</p>
          <p className="mt-2 text-xs">Claude reads this the next time it works on the post. To speed it up, tell it in the chat.</p>
        </div>
      )}
      <Card>
        <Tabs value={current.page} onChange={setTab} tabs={item.posts.map((p) => [p.page, p.name])} />
        <PagePost name={item.package} post={current} onCancel={setDialog} run={run} busy={busy} />
      </Card>

      <Modal
        open={dialog === "approve"}
        onClose={close}
        title="Approve this post?"
        footer={<><Button variant="secondary" onClick={close}>Not yet</Button><Button icon={Check} onClick={approve} busy={busy}>Approve</Button></>}
      >
        <ul className="space-y-2 text-sm text-slate-700">
          {waiting.map((p) => (
            <li key={p.page} className="flex justify-between gap-4">
              <span className="font-medium">{p.name}</span>
              <span className="text-right">{!p.connected ? "You post it by hand" : !p.past ? dateTime(p.due_at) : late ? "In the next few minutes" : "Time has passed, stays here"}</span>
            </li>
          ))}
        </ul>
        {past.length > 0 && (
          <label className="flex items-start gap-2 text-sm text-slate-700">
            <input type="checkbox" className="mt-0.5" checked={late} onChange={(e) => setLate(e.target.checked)} />
            Post now on {past.map((p) => p.name).join(", ")}, even though the planned time has passed
          </label>
        )}
        <p className="text-sm text-slate-500">You can cancel a scheduled post until it goes out.</p>
      </Modal>

      <Modal
        open={dialog === "changes"}
        onClose={close}
        title="What should change?"
        footer={<><Button variant="secondary" onClick={close}>Close</Button><Button onClick={askChanges} busy={busy} disabled={!note.trim()}>Save</Button></>}
      >
        <Textarea label="Your note" rows={5} maxLength={2000} value={note} onChange={(e) => setNote(e.target.value)} placeholder="For example: make the headline shorter, and use a school instead of a shop" />
      </Modal>

      <Confirm
        open={!!dialog && typeof dialog === "object"}
        onClose={close}
        onConfirm={cancel}
        busy={busy}
        title={`Don't post on ${dialog?.name}?`}
        message="It will not go out on this page, and its files are removed from the website. The other pages are not affected."
        confirmLabel="Don't post"
      />
    </>
  );
}

export default function SocialPostDetail() {
  const { name } = useParams();
  const res = useApi(`social/posts/${name}`);
  return (
    <>
      <Link to="/social" className="mb-4 inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"><ArrowLeft className="h-4 w-4" /> Social media</Link>
      <Async result={res}>{(d) => <Detail key={name} d={d} reload={res.reload} />}</Async>
    </>
  );
}
