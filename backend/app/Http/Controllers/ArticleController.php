<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\ArticleInteraction;
use App\Models\Author;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Services\CloudinaryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ArticleController extends Controller
{
    protected $cloudinaryService;

    public function __construct(CloudinaryService $cloudinaryService)
    {
        $this->cloudinaryService = $cloudinaryService;
    }

    public function index(Request $request)
    {
        $requestedStatus = $request->query('status');
        if ($requestedStatus !== null && ! in_array($requestedStatus, ['draft', 'published', 'archived'], true)) {
            return response()->json(['message' => 'Invalid article status'], 422);
        }

        $query = Article::with(['author.user:id,name', 'categories', 'tags'])
            ->withCount(['interactions as likes_count' => function ($query) {
                $query->where('type', 'liked');
            }])
            ->withExists(['interactions as is_liked' => function ($query) {
                $query->where('user_id', Auth::id())->where('type', 'liked');
            }]);

        if ($requestedStatus && $requestedStatus !== 'published') {
            $user = $request->user();
            if ($user->isAdmin() || $user->isModerator()) {
                $query->where('status', $requestedStatus);
            } elseif ($user->role === User::ROLE_AUTHOR && $user->author) {
                $query->where('status', $requestedStatus)
                    ->where('author_id', $user->author->id);
            } else {
                return response()->json(['error' => 'Access denied for unpublished articles'], 403);
            }
        } else {
            $query->published();
        }

        $query->latest($requestedStatus === 'draft' ? 'created_at' : 'published_at');

        // Filter by category if provided
        if ($request->has('category') && $request->category) {
            $query->whereHas('categories', function ($q) use ($request) {
                $operator = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
                $q->where('name', $operator, $request->category);
            });
        }

        // Filter by limit if provided - max 100 to prevent DoS
        $limit = min(max((int) $request->get('limit', 10), 1), 100);
        $articles = $query->paginate($limit);

        if (request()->wantsJson()) {
            return response()->json($articles);
        }

        return view('articles.index', compact('articles'));
    }

    public function publicIndex(Request $request)
    {
        // Validate and limit pagination parameters
        $limit = min(max((int) $request->get('limit', 10), 1), 100);

        $articles = Article::published()
            ->with(['author.user:id,name', 'categories', 'tags'])
            ->withCount(['interactions as likes_count' => function ($query) {
                $query->where('type', 'liked');
            }])
            ->latest('published_at')
            ->paginate($limit);

        return response()->json($articles);
    }

    public function publicSearch(Request $request)
    {
        $query = $request->get('q', '');
        $page = max(1, (int) $request->get('page', 1));
        $perPage = min(50, max(10, (int) $request->get('per_page', 20)));

        $query = trim($query);
        $query = str_replace('\\', '\\\\', $query);
        $query = str_replace(['%', '_'], ['\\%', '\\_'], $query);

        if (strlen($query) < 3) {
            return response()->json([
                'data' => [],
                'meta' => [
                    'current_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'last_page' => 1,
                ],
            ]);
        }

        if (strlen($query) > 100) {
            return response()->json(['message' => 'Search query too long'], 400);
        }

        $articles = Article::published()
            ->with(['author.user:id,name', 'categories'])
            ->where(function ($q) use ($query) {
                $driver = \Illuminate\Support\Facades\DB::connection()->getDriverName();
                $like = $driver === 'pgsql' ? 'ILIKE' : 'LIKE';
                $q->where('title', $like, "%{$query}%")
                    ->orWhere('excerpt', $like, "%{$query}%")
                    ->orWhere('content', $like, "%{$query}%");
            })
            ->latest('published_at')
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data' => $articles->items(),
            'meta' => [
                'current_page' => $articles->currentPage(),
                'per_page' => $articles->perPage(),
                'total' => $articles->total(),
                'last_page' => $articles->lastPage(),
            ],
        ]);
    }

    public function publicBySlug($slug)
    {
        $article = Article::published()
            ->with(['author.user:id,name', 'categories', 'tags'])
            ->where('slug', $slug)
            ->firstOrFail();

        return response()->json($article);
    }

    public function publicById($id)
    {
        $article = Article::published()
            ->with(['author.user:id,name', 'categories', 'tags'])
            ->find($id);
        if (! $article) {
            return response()->json(['message' => 'Article not found'], 404);
        }

        return response()->json($article);
    }

    public function latestArticles()
    {
        // Use a new cache key to avoid pulling the old bloated cache from the database
        $articles = \Illuminate\Support\Facades\Cache::remember('latest_articles_optimized_v2', 300, function () {
            return Article::published()
                ->select('id', 'title', 'slug', 'excerpt', 'featured_image', 'published_at', 'author_id')
                ->with(['author.user:id,name', 'categories'])
                ->latest('published_at')
                ->take(6)
                ->get();
        });

        return response()->json($articles);
    }

    public function create()
    {
        $categories = Category::all();
        $tags = Tag::all();

        return view('articles.create', compact('categories', 'tags'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'category_id' => 'required|exists:categories,id',
            'tags' => 'array',
            'tags.*' => 'string',
            'featured_image' => 'nullable|image|mimes:jpeg,png,jpg|max:5120',
            'author_name' => 'required|string',
            'status' => 'nullable|in:draft,published,archived',
        ]);

        // Admins and moderators can create articles.
        $user = Auth::user();
        if (! $user || (! $user->isAdmin() && ! $user->isModerator())) {
            return response()->json(['error' => 'Staff access required'], 403);
        }

        // Find or create author by name
        $authorUser = User::where('name', $validated['author_name'])->first();

        if (! $authorUser) {
            return response()->json(['error' => 'Author user not found'], 404);
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $validated, $authorUser) {
            $imagePath = null;
            if ($request->hasFile('featured_image')) {
                try {
                    $imagePath = $this->cloudinaryService->uploadImage($request->file('featured_image'));
                    Log::info('Article image uploaded', ['path' => $imagePath]);
                } catch (\Exception $e) {
                    Log::error('Image upload failed', ['error' => $e->getMessage()]);

                    // Bubble up the exception to return a specific 422 error to the user
                    return response()->json(['error' => 'Featured image failed to upload to Cloudinary. Please try again.'], 422);
                }
            }

            $author = Author::firstOrCreate(
                ['user_id' => $authorUser->id],
                ['bio' => '']
            );
            if (! $authorUser->isAdmin() && ! $authorUser->isModerator()) {
                $authorUser->update(['role' => User::ROLE_AUTHOR]);
            }

            // Slug generation is handled automatically by the Article Model's boot method
            // This prevents duplicate code and avoids race conditions without explicit locking.

            $status = $request->get('status', 'published');
            $article = Article::create([
                'title' => $validated['title'],
                // 'slug' is generated by Model boot method
                'content' => $validated['content'],
                'author_id' => $author->id,
                'author_name' => $validated['author_name'], // Store the custom author name
                'status' => $status,
                'published_at' => $status === 'published' ? now() : null,
                'excerpt' => Str::limit($validated['content'], 150),
                'featured_image' => $imagePath,
            ]);

            $article->categories()->attach($validated['category_id']);

            if (! empty($validated['tags'])) {
                $tagIds = [];
                foreach ($validated['tags'] as $tagName) {
                    $tag = Tag::firstOrCreate(['name' => trim($tagName)]);
                    $tagIds[] = $tag->id;
                }
                $article->tags()->sync($tagIds);
            }

            return response()->json($article->load(['author.user:id,name', 'categories', 'tags']), 201);
        });
    }

    public function show(Article $article)
    {
        $this->authorize('view', $article);

        try {
            if (request()->wantsJson()) {
                $article->load(['author.user:id,name', 'categories', 'tags']);
                $article->loadCount(['interactions as likes_count' => function ($query) {
                    $query->where('type', 'liked');
                }]);
                if (Auth::check()) {
                    $article->loadExists(['interactions as is_liked' => function ($query) {
                        $query->where('user_id', Auth::id())->where('type', 'liked');
                    }]);
                }

                return response()->json($article);
            }

            return view('articles.show', compact('article'));
        } catch (\Exception $e) {
            Log::error('Error in ArticleController@show: '.$e->getMessage());

            return response()->json(['error' => 'Failed to load article'], 500);
        }
    }

    // Public-facing: show published article by slug
    public function publicShow(string $slug)
    {
        $article = Article::published()
            ->with(['author.user:id,name', 'categories', 'tags'])
            ->withCount(['interactions as likes_count' => function ($query) {
                $query->where('type', 'liked');
            }])
            ->where('slug', $slug)
            ->firstOrFail();

        $related = \App\Models\Article::published()
            ->where('id', '!=', $article->id)
            ->whereHas('categories', function ($q) use ($article) {
                $q->whereIn('categories.id', $article->categories->pluck('id'));
            })
            ->with(['author.user:id,name'])
            ->latest('published_at')
            ->take(4)
            ->get();

        return view('articles.show', compact('article', 'related'));
    }

    public function edit(Article $article)
    {
        $categories = Category::all();
        $tags = Tag::all();

        return view('articles.edit', compact('article', 'categories', 'tags'));
    }

    public function update(Request $request, Article $article)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'category' => 'required|string',
            'tags' => 'required|string',
            'featured_image' => 'nullable|image|mimes:jpeg,png,jpg|max:5120',
            'author' => 'required|string|min:1',
            'status' => 'sometimes|in:draft,published,archived',
        ]);

        $oldValues = $article->toArray();

        // Authorize using policy (admins and moderators may update per policy)
        $this->authorize('update', $article);

        // Find user by name, then get their author profile
        $authorUser = User::where('name', $request->author)->first();
        if (! $authorUser) {
            return response()->json(['error' => 'Author user not found'], 404);
        }

        $author = Author::where('user_id', $authorUser->id)->first();
        if (! $author) {
            return response()->json(['error' => 'Author profile not found'], 404);
        }

        // The original slug is maintained. If the title is dirty and slug is empty, the Model boot handles it.

        $data = [
            'title' => $request->title,
            'content' => $request->input('content'),
            'author_id' => $author->id,
            'excerpt' => Str::limit($request->input('content'), 150),
        ];

        // Handle status update
        if ($request->has('status')) {
            $data['status'] = $request->status;
            if ($request->status === 'published' && ! $article->published_at) {
                $data['published_at'] = now();
            }
        }

        if ($request->hasFile('featured_image')) {
            try {
                $imagePath = $this->cloudinaryService->uploadImage($request->file('featured_image'));
                if ($imagePath) {
                    $data['featured_image'] = $imagePath;
                }
            } catch (\Exception $e) {
                \Log::error('Cloudinary upload exception during update: '.$e->getMessage());

                return response()->json(['error' => 'Featured image failed to upload to Cloudinary. Please try again.'], 422);
            }
        }

        $article->update($data);

        // Handle category
        if ($request->category) {
            $category = Category::firstOrCreate(['name' => $request->category]);
            $article->categories()->sync([$category->id]);
        }

        // Handle tags
        if ($request->tags) {
            $tags = explode(',', $request->tags);
            $tagIds = [];
            foreach ($tags as $tagName) {
                $tag = Tag::firstOrCreate(['name' => trim($tagName)]);
                $tagIds[] = $tag->id;
            }
            $article->tags()->sync($tagIds);
        }

        // Logging removed as Log model is not available

        return response()->json($article->load(['author.user:id,name', 'categories', 'tags']));
    }

    public function destroy(Article $article)
    {
        $this->authorize('delete', $article);

        try {
            $oldValues = $article->toArray();

            $article->delete();

            return response()->json(['message' => 'Article deleted successfully']);
        } catch (\Exception $e) {
            Log::error('Article deletion failed', ['article_id' => $article->id, 'error' => $e->getMessage()]);

            return response()->json(['error' => 'Failed to delete article'], 500);
        }
    }

    public function like(Article $article)
    {
        abort_unless($article->status === 'published', 404);

        $existing = ArticleInteraction::where('user_id', Auth::id())
            ->where('article_id', $article->id)
            ->where('type', 'liked')
            ->first();

        if ($existing) {
            $existing->delete();

            return response()->json(['liked' => false, 'likes_count' => $article->interactions()->where('type', 'liked')->count()]);
        }

        ArticleInteraction::create([
            'user_id' => Auth::id(),
            'article_id' => $article->id,
            'type' => 'liked',
        ]);

        return response()->json(['liked' => true, 'likes_count' => $article->interactions()->where('type', 'liked')->count()]);
    }

    public function share(Article $article)
    {
        ArticleInteraction::updateOrCreate(
            [
                'user_id' => Auth::id(),
                'article_id' => $article->id,
                'type' => 'shared',
            ],
            []
        );

        return back()->with('success', 'Article shared!');
    }

    public function getLikedArticles(Request $request)
    {
        // Validate pagination parameters
        $perPage = min(max((int) $request->get('per_page', 10), 1), 100);
        $page = max((int) $request->get('page', 1), 1);

        $articles = Article::whereHas('interactions', function ($query) {
            $query->where('user_id', Auth::id())
                ->where('type', 'liked');
        })
            ->with(['author.user:id,name', 'categories', 'tags'])
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json($articles);
    }

    public function getSharedArticles(Request $request)
    {
        // Validate pagination parameters
        $perPage = min(max((int) $request->get('per_page', 10), 1), 100);
        $page = max((int) $request->get('page', 1), 1);

        $articles = Article::whereHas('interactions', function ($query) {
            $query->where('user_id', Auth::id())
                ->where('type', 'shared');
        })
            ->with(['author.user:id,name', 'categories', 'tags'])
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json($articles);
    }

    public function getArticlesByAuthor(Request $request, $authorId)
    {
        $author = Author::find($authorId);
        if (! $author) {
            return response()->json(['error' => 'Author not found'], 404);
        }

        $query = Article::where('author_id', $authorId)
            ->with(['author.user:id,name', 'categories', 'tags']);

        $status = $request->query('status', 'published');
        if (! in_array($status, ['draft', 'published', 'archived'], true)) {
            return response()->json(['message' => 'Invalid article status'], 422);
        }

        if ($status !== 'published') {
            $user = $request->user();
            $isStaff = $user->isAdmin() || $user->isModerator();
            $isOwnAuthor = $user->role === User::ROLE_AUTHOR && $user->author?->id === $author->id;
            if (! $isStaff && ! $isOwnAuthor) {
                return response()->json(['error' => 'Access denied for unpublished articles'], 403);
            }
            $query->where('status', $status);
        } else {
            $query->published();
        }

        $query->latest('published_at');

        // Validate pagination parameters
        $perPage = min(max((int) $request->get('per_page', 10), 1), 100);
        $page = max((int) $request->get('page', 1), 1);

        $articles = $query->paginate($perPage, ['*'], 'page', $page);

        // Add article count to response
        $articleCount = Article::where('author_id', $authorId)
            ->where('status', $status)
            ->count();

        return response()->json([
            'articles' => $articles,
            'article_count' => $articleCount,
            'author' => $author->load(['user:id,name']),
        ]);
    }

    // Public version of getArticlesByAuthor (no auth required)
    public function getArticlesByAuthorPublic(Request $request, $authorId)
    {
        $author = Author::find($authorId);
        if (! $author) {
            return response()->json(['error' => 'Author not found'], 404);
        }

        $query = Article::where('author_id', $authorId)
            ->with(['author.user:id,name', 'categories', 'tags']);

        // Enforce published status for public endpoint unequivocally
        $query->published();

        $query->latest('published_at');

        // Validate pagination parameters
        $perPage = min(max((int) $request->get('per_page', 10), 1), 100);
        $page = max((int) $request->get('page', 1), 1);

        $articles = $query->paginate($perPage, ['*'], 'page', $page);

        $articleCount = Article::where('author_id', $authorId)
            ->where('status', 'published')
            ->count();

        return response()->json([
            'articles' => $articles,
            'article_count' => $articleCount,
            'author' => $author->load(['user:id,name']),
        ]);
    }
}
