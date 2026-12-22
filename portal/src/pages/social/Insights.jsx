import { useState } from "react";
import { ExternalLink, RefreshCw } from "lucide-react";
import { api } from "../../lib/api";
import { date, dateTime } from "../../lib/format";
import { useApi, useAction, Async, Card, Table, Badge, Button, Select, Stat, Tabs } from "../../components/ui";

const TYPES = { VIDEO: "Reel", IMAGE: "Picture", CAROUSEL_ALBUM: "Carousel", TEXT_POST: "Text" };
const seconds = (ms) => (ms == null ? "—" : `${(ms / 1000).toFixed(1)} s`);
const percent = (n) => (n == null ? "—" : `${Number(n).toFixed(0)}%`);
const sum = (posts, ...keys) => (posts.every((p) => keys.every((k) => p[k] == null)) ? "—" : posts.reduce((t, p) => t + keys.reduce((s, k) => s + Number(p[k] || 0), 0), 0).toLocaleString("en-IN"));
const average = (values) => {
  const known = values.filter((v) => v != null);
  return known.length ? known.reduce((a, b) => a + Number(b), 0) / known.length : null;
};

/** Per page: table columns [key, label, format?] and the summary above it. */
const PAGES = {
  instagram: {
    name: "Instagram",
    columns: [["views", "Views"], ["reach", "Reach"], ["like_count", "Likes"], ["comments_count", "Comments"], ["saved", "Saves"], ["shares", "Shares"], ["ig_reels_avg_watch_time", "Average watch", seconds], ["reels_skip_rate", "Skipped", percent]],
    summary: (d) => [
      ["Followers", d.followers ?? "—"],
      ["Views", sum(d.posts, "views")],
      ["Saves and shares", sum(d.posts, "saved", "shares")],
      ["Reels skipped", percent(average(d.posts.map((p) => p.reels_skip_rate))), "Average. Lower is better"],
    ],
  },
  facebook: {
    name: "Facebook",
    columns: [["reactions", "Reactions"], ["comments", "Comments"], ["shares", "Shares"]],
    summary: (d) => [["Reactions", sum(d.posts, "reactions")], ["Comments", sum(d.posts, "comments")], ["Shares", sum(d.posts, "shares")]],
    note: "For views and reach on Facebook, open Meta Business Suite.",
  },
  threads: {
    name: "Threads",
    columns: [["views", "Views"], ["likes", "Likes"], ["replies", "Replies"], ["reposts", "Reposts"], ["quotes", "Quotes"]],
    summary: (d) => [["Views", sum(d.posts, "views")], ["Likes", sum(d.posts, "likes")], ["Replies", sum(d.posts, "replies")]],
  },
};

function PageInsights({ page, data }) {
  const { columns, summary, note } = PAGES[page];
  const [sort, setSort] = useState("timestamp");
  const posts = sort === "timestamp" ? data.posts : [...data.posts].sort((a, b) => Number(b[sort] ?? -1) - Number(a[sort] ?? -1));
  return (
    <div className="space-y-4">
      {data.problem && <p className="rounded-lg bg-amber-50 p-4 text-sm text-amber-800">Some numbers could not be read. {data.problem}</p>}
      {data.posts.length > 0 && (
        <>
          <p className="text-sm text-slate-500">Totals for the latest {data.posts.length === 1 ? "post" : `${data.posts.length} posts`}.{note ? ` ${note}` : ""}</p>
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            {summary(data).map(([label, value, hint]) => <Stat key={label} label={label} value={value} hint={hint} />)}
          </div>
          <Select
            label="Sort by"
            className="max-w-48"
            value={sort}
            onChange={(e) => setSort(e.target.value)}
            options={[["timestamp", "Newest"], ...columns.map(([key, label]) => [key, label])]}
          />
        </>
      )}
      <Card padded={false}>
        <Table
          rows={posts.map((p) => ({ ...p, id: p.permalink }))}
          empty="No numbers to show."
          columns={[
            { key: "timestamp", label: "Posted", render: (r) => <span className="whitespace-nowrap">{date(r.timestamp)}</span> },
            { key: "text", label: "Post", className: "min-w-56", render: (r) => (
              <>
                <a href={r.permalink} target="_blank" rel="noopener noreferrer" className="text-brand-700 hover:underline">
                  {r.caption || r.text || "Open post"} <ExternalLink className="inline h-3.5 w-3.5" />
                </a>
                {TYPES[r.media_type] && <div className="mt-1"><Badge>{TYPES[r.media_type]}</Badge></div>}
              </>
            ) },
            ...columns.map(([key, label, format]) => ({ key, label, align: "right", render: format && ((r) => format(r[key])) })),
          ]}
        />
      </Card>
    </div>
  );
}

export default function Insights() {
  const res = useApi("social/insights");
  const [run, busy] = useAction();
  const [page, setPage] = useState("instagram");
  const refresh = () => run(async () => {
    await api("social/insights?fresh=1");
    res.reload();
  }, "Numbers updated");
  return (
    <Async result={res}>
      {(d) => (
        <>
          <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
            <p className="text-sm text-slate-500">Updated {dateTime(new Date(d.at * 1000).toISOString())}. Wait a day before judging a new post.</p>
            <Button size="sm" variant="secondary" icon={RefreshCw} onClick={refresh} busy={busy}>Refresh</Button>
          </div>
          <Tabs value={page} onChange={setPage} tabs={Object.entries(PAGES).map(([key, p]) => [key, p.name])} />
          <PageInsights key={page} page={page} data={d.pages[page]} />
        </>
      )}
    </Async>
  );
}
