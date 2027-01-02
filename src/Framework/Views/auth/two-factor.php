<div class="row justify-content-center">
    <div class="col-md-6">
        <div class="card">
            <div class="card-body">
                <h3 class="card-title text-center mb-4">Two-factor sign-in</h3>
                <?php if (isset($error)): ?>
                    <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>
                <form action="/login/two-factor" method="POST">
                    <div class="mb-3">
                        <label for="two_factor_code" class="form-label">Code of your authenticator app, or a recovery code</label>
                        <input type="text" class="form-control" id="two_factor_code" name="two_factor_code" autocomplete="one-time-code" autofocus required>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Continue</button>
                </form>
            </div>
        </div>
    </div>
</div>
