<div class="card narrow">
<h1><?= h(config()['shop_name']) ?></h1>
<?= form('login', 'stack') ?>
<label>Username <input name="username" required autofocus></label>
<label>Password <input name="password" type="password" required></label>
<button>Log in</button>
</form>
</div>
