package ru.pechenev.familymovies;

import static android.view.ViewGroup.LayoutParams.MATCH_PARENT;
import static android.view.ViewGroup.LayoutParams.WRAP_CONTENT;

import android.app.Activity;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.content.res.ColorStateList;
import android.graphics.Bitmap;
import android.graphics.Insets;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.graphics.drawable.RippleDrawable;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.provider.Settings;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowInsets;
import android.view.WindowInsetsController;
import android.webkit.CookieManager;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.ScrollView;
import android.widget.TextView;
import android.widget.Toast;
import android.window.OnBackInvokedDispatcher;

import java.io.ByteArrayInputStream;
import java.util.Collections;

public final class MainActivity extends Activity {
    private static final String HOME = "http://192.168.1.1:81/giga-family.php";
    private static final String LOCAL_NETWORK = "android.permission.ACCESS_LOCAL_NETWORK";
    private static final int NETWORK_PERMISSION_REQUEST = 1;

    private WebView page;
    private ProgressBar progress;
    private ScrollView message;
    private TextView heading;
    private TextView description;
    private Button tryAgain;
    private String lastUrl = HOME;
    private boolean waitingForNetworkPermission;

    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(getColor(R.color.screen));
        setContentView(root);
        applySystemInsets(root);
        addBrowser(root);
        addMessagePanel(root);

        if (Build.VERSION.SDK_INT >= 33) {
            getOnBackInvokedDispatcher().registerOnBackInvokedCallback(
                    OnBackInvokedDispatcher.PRIORITY_DEFAULT, this::goBackOrFinish);
        }
        if (state != null) {
            String savedUrl = state.getString("url");
            if (savedUrl != null && isFamilyPage(Uri.parse(savedUrl))) {
                lastUrl = savedUrl;
            }
        }
        if (!hasNetworkPermission()) {
            showPermissionPanel();
            if (!permissionWasRequested()) {
                askForNetworkPermission();
            }
            return;
        }
        Bundle webState = state == null ? null : state.getBundle("web");
        if (webState != null && page.restoreState(webState) != null) {
            return;
        }
        loadPage(lastUrl);
    }

    private void applySystemInsets(FrameLayout root) {
        if (Build.VERSION.SDK_INT < 30) {
            return;
        }
        getWindow().setDecorFitsSystemWindows(false);
        WindowInsetsController bars = getWindow().getInsetsController();
        if (bars != null) {
            bars.setSystemBarsAppearance(0, WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS
                    | WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS);
        }
        root.setOnApplyWindowInsetsListener((view, insets) -> {
            Insets safe = insets.getInsets(WindowInsets.Type.systemBars()
                    | WindowInsets.Type.displayCutout() | WindowInsets.Type.ime());
            view.setPadding(safe.left, safe.top, safe.right, safe.bottom);
            return WindowInsets.CONSUMED;
        });
        root.requestApplyInsets();
    }

    private void addBrowser(FrameLayout root) {
        page = new WebView(this);
        page.setBackgroundColor(getColor(R.color.screen));
        WebSettings settings = page.getSettings();
        settings.setAllowFileAccess(false);
        settings.setAllowContentAccess(false);
        settings.setJavaScriptEnabled(true);
        settings.setJavaScriptCanOpenWindowsAutomatically(false);
        settings.setSupportMultipleWindows(false);
        CookieManager.getInstance().setAcceptCookie(true);

        page.setWebViewClient(new WebViewClient() {
            @Override
            public WebResourceResponse shouldInterceptRequest(WebView view, WebResourceRequest request) {
                Uri url = request.getUrl();
                if (isFamilyPage(url) || (!request.isForMainFrame() && isCinemaImage(url))) {
                    return null;
                }
                return new WebResourceResponse("text/plain", "UTF-8", 403, "Forbidden",
                        Collections.emptyMap(), new ByteArrayInputStream(new byte[0]));
            }

            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri url = request.getUrl();
                if (isFamilyPage(url)) {
                    return false;
                }
                if (request.isForMainFrame() && isLostFilm(url)) {
                    openLostFilm(url);
                }
                return true;
            }

            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                if (!isFamilyPage(Uri.parse(url))) {
                    view.stopLoading();
                    showOfflinePanel();
                    return;
                }
                lastUrl = url;
                showBrowser();
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame()) {
                    showOfflinePanel();
                }
            }
        });
        page.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onProgressChanged(WebView view, int value) {
                progress.setProgress(value);
                progress.setVisibility(value < 100 && page.getVisibility() == View.VISIBLE
                        ? View.VISIBLE : View.GONE);
            }
        });
        root.addView(page, new FrameLayout.LayoutParams(MATCH_PARENT, MATCH_PARENT));

        progress = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        progress.setProgressTintList(ColorStateList.valueOf(getColor(R.color.accent)));
        progress.setVisibility(View.GONE);
        root.addView(progress, new FrameLayout.LayoutParams(MATCH_PARENT, dp(3), Gravity.TOP));
    }

    private void addMessagePanel(FrameLayout root) {
        message = new ScrollView(this);
        message.setFillViewport(true);
        message.setBackgroundColor(getColor(R.color.screen));
        message.setVisibility(View.GONE);
        root.addView(message, new FrameLayout.LayoutParams(MATCH_PARENT, MATCH_PARENT));

        LinearLayout content = new LinearLayout(this);
        content.setOrientation(LinearLayout.VERTICAL);
        content.setGravity(Gravity.CENTER);
        content.setPadding(dp(28), dp(24), dp(28), dp(24));
        message.addView(content, new ScrollView.LayoutParams(MATCH_PARENT, WRAP_CONTENT));

        ImageView icon = new ImageView(this);
        icon.setImageResource(R.drawable.giga_family_cat);
        icon.setScaleType(ImageView.ScaleType.CENTER_CROP);
        icon.setBackground(rounded(getColor(R.color.surface), 20));
        icon.setClipToOutline(true);
        content.addView(icon, new LinearLayout.LayoutParams(dp(88), dp(88)));

        heading = new TextView(this);
        heading.setTextColor(getColor(R.color.foreground));
        heading.setTextSize(26);
        heading.setTypeface(Typeface.create("sans-serif-medium", Typeface.NORMAL));
        heading.setGravity(Gravity.CENTER);
        addPanelElement(content, heading, 22);

        description = new TextView(this);
        description.setTextColor(getColor(R.color.muted));
        description.setTextSize(16);
        description.setGravity(Gravity.CENTER);
        addPanelElement(content, description, 8);

        tryAgain = new Button(this);
        tryAgain.setAllCaps(false);
        tryAgain.setMinHeight(dp(48));
        tryAgain.setTextColor(getColor(R.color.on_accent));
        tryAgain.setPadding(dp(20), 0, dp(20), 0);
        tryAgain.setBackground(new RippleDrawable(ColorStateList.valueOf(0x26000000),
                rounded(getColor(R.color.accent), 12), null));
        addPanelElement(content, tryAgain, 24);
    }

    private void addPanelElement(LinearLayout content, View child, int margin) {
        LinearLayout.LayoutParams layout = new LinearLayout.LayoutParams(WRAP_CONTENT, WRAP_CONTENT);
        layout.topMargin = dp(margin);
        content.addView(child, layout);
    }

    private GradientDrawable rounded(int color, int radius) {
        GradientDrawable shape = new GradientDrawable();
        shape.setColor(color);
        shape.setCornerRadius(dp(radius));
        return shape;
    }

    private int dp(int value) {
        return Math.round(value * getResources().getDisplayMetrics().density);
    }

    private void loadPage(String url) {
        showBrowser();
        page.loadUrl(url);
    }

    private void showBrowser() {
        waitingForNetworkPermission = false;
        message.setVisibility(View.GONE);
        page.setVisibility(View.VISIBLE);
    }

    private void showOfflinePanel() {
        showMessage(R.string.offline_heading, R.string.offline_text, R.string.retry, () -> loadPage(lastUrl));
    }

    private void showPermissionPanel() {
        waitingForNetworkPermission = true;
        boolean openSettings = permissionWasRequested() && !shouldShowRequestPermissionRationale(LOCAL_NETWORK);
        showMessage(R.string.permission_heading, R.string.permission_text,
                openSettings ? R.string.open_settings : R.string.allow_network,
                openSettings ? this::openPermissionSettings : this::askForNetworkPermission);
    }

    private void showMessage(int title, int body, int action, Runnable callback) {
        progress.setVisibility(View.GONE);
        page.setVisibility(View.GONE);
        heading.setText(title);
        description.setText(body);
        tryAgain.setText(action);
        tryAgain.setOnClickListener(view -> callback.run());
        message.setVisibility(View.VISIBLE);
    }

    private static boolean isFamilyPage(Uri url) {
        return isGigaOrigin(url) && "/giga-family.php".equals(url.getEncodedPath());
    }

    private static boolean isGigaOrigin(Uri url) {
        return "http".equals(url.getScheme()) && "192.168.1.1".equals(url.getHost())
                && url.getPort() == 81 && url.getUserInfo() == null;
    }

    private static boolean isCinemaImage(Uri url) {
        if (isGigaOrigin(url)) {
            return "/giga-family-icon.png".equals(url.getEncodedPath());
        }
        String path = url.getEncodedPath();
        return "https".equals(url.getScheme()) && "image.tmdb.org".equals(url.getHost())
                && url.getUserInfo() == null && (url.getPort() == -1 || url.getPort() == 443)
                && path != null && path.startsWith("/t/p/");
    }

    private static boolean isLostFilm(Uri url) {
        return "https".equals(url.getScheme()) && url.getUserInfo() == null
                && ("www.lostfilm.tv".equals(url.getHost()) || "lostfilm.tv".equals(url.getHost()));
    }

    private void openLostFilm(Uri url) {
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, url));
        } catch (ActivityNotFoundException failure) {
            Toast.makeText(this, R.string.open_link_failed, Toast.LENGTH_SHORT).show();
        }
    }

    private boolean hasNetworkPermission() {
        return Build.VERSION.SDK_INT < 37 || checkSelfPermission(LOCAL_NETWORK) == PackageManager.PERMISSION_GRANTED;
    }

    private boolean permissionWasRequested() {
        return getPreferences(MODE_PRIVATE).getBoolean("localNetworkRequested", false);
    }

    private void askForNetworkPermission() {
        getPreferences(MODE_PRIVATE).edit().putBoolean("localNetworkRequested", true).apply();
        requestPermissions(new String[]{LOCAL_NETWORK}, NETWORK_PERMISSION_REQUEST);
    }

    private void openPermissionSettings() {
        startActivity(new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", getPackageName(), null)));
    }

    @Override
    public void onRequestPermissionsResult(int request, String[] permissions, int[] results) {
        super.onRequestPermissionsResult(request, permissions, results);
        if (request != NETWORK_PERMISSION_REQUEST) {
            return;
        }
        if (hasNetworkPermission()) {
            loadPage(lastUrl);
        } else {
            showPermissionPanel();
        }
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (waitingForNetworkPermission && hasNetworkPermission()) {
            loadPage(lastUrl);
        }
    }

    @Override
    protected void onPause() {
        CookieManager.getInstance().flush();
        super.onPause();
    }

    @Override
    protected void onDestroy() {
        ((ViewGroup) page.getParent()).removeView(page);
        page.destroy();
        super.onDestroy();
    }

    private void goBackOrFinish() {
        if (page.canGoBack() && hasNetworkPermission()) {
            page.goBack();
        } else {
            finish();
        }
    }

    @Override
    @SuppressWarnings("deprecation")
    public void onBackPressed() {
        goBackOrFinish();
    }

    @Override
    protected void onSaveInstanceState(Bundle state) {
        super.onSaveInstanceState(state);
        state.putString("url", lastUrl);
        if (page.getVisibility() == View.VISIBLE) {
            Bundle webState = new Bundle();
            page.saveState(webState);
            state.putBundle("web", webState);
        }
    }
}
