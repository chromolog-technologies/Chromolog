import { useState } from "react";
import { useNavigate } from "react-router-dom";
import { date } from "../../lib/format";
import { useApi, Async, PageHeader, Card, Table, Badge, Tabs } from "../../components/ui";
import Insights from "./Insights";
import { STATUS_TEXT } from "./status";

function Posts() {
  const res = useApi("social/posts");
  const navigate = useNavigate();
  return (
    <Card padded={false}>
      <Async result={res}>
        {(d) => (
          <Table
            rows={d.items}
            onRowClick={(r) => navigate(`/social/${r.package}`)}
            empty="No posts yet. Each evening's post appears here once it is sent for approval."
            columns={[
              { key: "date", label: "Date", render: (r) => <span className="whitespace-nowrap">{date(r.date)}</span> },
              { key: "title", label: "Post", render: (r) => <span className="font-medium text-slate-900">{r.title}</span> },
              { key: "posts", label: "Pages", render: (r) => (
                <div className="flex flex-wrap gap-1.5">
                  {r.posts.map((p) => <Badge key={p.page} status={p.status}>{p.name}: {STATUS_TEXT[p.status] || p.status}</Badge>)}
                </div>
              ) },
            ]}
          />
        )}
      </Async>
    </Card>
  );
}

function Connections() {
  const res = useApi("social/pages");
  return (
    <Card padded={false}>
      <Async result={res}>
        {(d) => (
          <Table
            rows={d.pages}
            columns={[
              { key: "name", label: "Page" },
              { key: "status", label: "Status", render: (r) => (
                r.problem ? <Badge tone={r.connected ? "red" : "slate"}>{r.connected ? "Problem" : "Not connected"}</Badge> : <Badge tone="green">Connected</Badge>
              ) },
              { key: "problem", label: "Details", render: (r) => <span className="text-slate-600">{!r.connected ? "Post on this page by hand for now." : r.problem || "Approved posts go out automatically."}</span> },
            ]}
          />
        )}
      </Async>
    </Card>
  );
}

export default function SocialPosts() {
  const [tab, setTab] = useState("posts");
  return (
    <>
      <PageHeader title="Social media" subtitle="Nothing goes out until you approve it. Approved posts go out at their planned time." />
      <Tabs value={tab} onChange={setTab} tabs={[["posts", "Posts"], ["insights", "Insights"], ["connections", "Connections"]]} />
      {tab === "posts" && <Posts />}
      {tab === "insights" && <Insights />}
      {tab === "connections" && <Connections />}
    </>
  );
}
