<style>
body{background-color:#46BEF0;color:#fff;padding:1px;}
</style>

<div class="login-top">
 <h1><?php echo $title ?></h1>
</div>

<div class="login-div">

	<div class="login">
        <p style="color:#333"><b>ورود به حساب کاربری</b></p>
        
        <?php if (!empty($errors)): ?>
        <span style="color:red"><?php echo is_array($errors) ? implode('<br>', $errors) : $errors; ?></span>
        <?php endif; ?>
        
        <form action="<?php echo $base_url; ?>/admin/api/login" method="POST" id="admin-login-form">

        <input type="text" name="username" value="<?php echo isset($old_input['username']) ? htmlspecialchars($old_input['username']) : ''; ?>" class="input" placeholder="نام کاربری"/>

        <input type="password" name="password" value="" class="input" placeholder="گذرواژه"/>
        
        <div class="clear"></div>
        
        <label style="float:right;margin:10px 0">
            <input type="checkbox" name="stay" value="true"> مرا به خاطر بسپار
        </label>

        <?php if(isset($cap_protect) && $cap_protect): ?>
        <div style="float:left"><img src="<?php echo $base_url; ?>/captcha" alt="Captcha" class="captcha-img"></div>
        <div class="clear"></div>
        <input type="text" name="captcha"  class="input en" placeholder="تصویر امنیتی"/>
        <?php endif ?>

        <div><input type="submit" value="ورود" class="button"/></div>
        
        </form>
    </div>
    
</div>

<div>
<?php //var_dump($cap); ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const form = document.getElementById('admin-login-form');
    if (form) {
        form.addEventListener('submit', function(e) {
            e.preventDefault();
            
            const formData = new FormData(form);
            const data = {};
            formData.forEach((value, key) => {
                data[key] = value;
            });
            
            // Debug: log data being sent
            console.log('Sending login data:', data);
            
            fetch('<?php echo $base_url; ?>/admin/api/login', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(data)
            })
            .then(response => {
                console.log('Response status:', response.status);
                console.log('Response headers:', response.headers);
                // Check if response is ok
                if (!response.ok) {
                    return response.json().then(data => {
                        throw new Error(data.message || 'خطا در ورود');
                    });
                }
                return response.json();
            })
            .then(result => {
                console.log('Login result:', result);
                if (result.done === 1 || result.success === true) {
                    // Store token in localStorage
                    if (result.token) {
                        localStorage.setItem('admin_token', result.token);
                    }
                    // Always add token to URL as primary method (cookie may not work immediately after redirect)
                    var redirectUrl = '<?php echo $base_url; ?>/admin/home';
                    if (result.token) {
                        redirectUrl += '?token=' + encodeURIComponent(result.token);
                    }
                    // Wait a bit for cookie to be set, then redirect
                    setTimeout(function() {
                        console.log('Redirecting to:', redirectUrl);
                        window.location.href = redirectUrl;
                    }, 300);
                } else {
                    // Show error
                    const errorMsg = result.msg || result.message || 'خطا در ورود';
                    alert(errorMsg);
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('خطا در ارتباط با سرور: ' + error.message);
            });
        });
    }
});
</script>

</body>
</html>