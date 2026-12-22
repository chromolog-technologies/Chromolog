/** What each stage of a social media post is called on screen. */
export const STATUS_TEXT = {
  review: "Waiting for you",
  changes: "Changes asked",
  scheduled: "Scheduled",
  publishing: "Going out",
  posted: "Posted",
  failed: "Failed",
  missed: "Missed",
  cancelled: "Cancelled",
  manual: "Post by hand",
};

export const isWaiting = (post) => post.status === "review" || post.status === "changes";

export const mediaUrl = (name, post, file) => `social/posts/${name}/media/${post.page}/${file}`;
